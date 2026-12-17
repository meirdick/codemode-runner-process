# Engine protocol 3

The host (`ProcessRunner`, or the sandbox runner) starts one engine process for each run. They talk over the engine's stdin and stdout. stderr is for diagnostics only: the host keeps the first 8 KiB.

Contract 1 is protocol 3 (SPEC rule 12.4). `codemode-engine --version` prints `codemode-engine 0.2.0 protocol 3 quickjs-ng 0.18.0`.

## Framing

- One JSON object on each line, UTF-8, ending with `\n`. JSON escapes every newline in a value, so a message never holds a raw one.
- Every message has a type field `t`. Every engine message starts with the run token `n`.
- Cap on a line: `maxLineBytes` (4 MiB), both directions. The engine refuses to send a longer line and the host refuses to read one: the run ends with `limit` (rule 8.8). The first line that the engine reads is capped at 64 MiB, before it knows the limits.

## Host to engine

### `run` (the first line, exactly one)

```json
{"t":"run","v":3,"nonce":"9f1c…32 hex…","source":"return 1 + 2;","tools":["get_user"],
 "limits":{"timeoutMs":10000,"maxToolCalls":50,"maxOutputBytes":65536,"maxMemoryBytes":67108864,"maxStackBytes":2097152,"maxLineBytes":4194304},
 "nowMs":1765400000000,"seed":42,"input":"null"}
```

| Field | Meaning |
|---|---|
| `v` | Protocol version. The engine reads it before any other field. Another value: the engine writes `protocol mismatch: …` to stderr and exits with code 2, before `ready`. The host gives `misconfigured`. |
| `nonce` | The run token: 128 random bits, new for each run. |
| `source` | The program, form 1 or form 2 (SPEC section 3). |
| `tools` | The tool names. `tools` in the program is a frozen object with a null prototype and one function for each name. |
| `limits` | The `Limits` of the run, plus `maxStackBytes` (rule 12.8) and `maxLineBytes`. |
| `nowMs`, `seed` | Rule 9.3. `Date.now()` and `new Date()` return `nowMs` for the whole run. `Math.random()` is xorshift32 from `seed`. The host always sends both. |
| `input` | Rule 9.5. The JSON text of the record. The program reads it as the frozen global `input`. The host sends `"null"` when there is no record. |

### `result` (one for each `call`)

```json
{"t":"result","id":3,"ok":true,"value":{"id":7,"name":"Ada"}}
{"t":"result","id":4,"ok":false,"error":"Item 99 not found."}
```

`value` is the tool result as JSON (`CodeMode\Json::encode`). `error` is the text of `ToolCallFailed`: the program sees a rejected promise with an `Error` whose `message` is that text.

## Engine to host

### `ready` (exactly one, before the program)

```json
{"n":"9f1c…","t":"ready","protocol":2,"sandbox":"close-fds+rlimits+nodump+seccomp"}
```

The engine sends it after the kernel layers are in place and the harness is set up, and before it compiles the program. It is the program start: `timeoutMs` and `RunResult::$durationMs` count from it (rule 8.2).

- Before `ready`, a stop of the engine is a fault of the runner: `unreachable`, or `misconfigured` for a protocol mismatch.
- On Linux the host requires `seccomp` in `sandbox`. Without it the host kills the engine and gives `misconfigured`. The engine also fails closed: when it cannot apply a layer, it exits with code 2 before `ready`.
- A `done` before `ready`: `misconfigured`.

### `call`

```json
{"n":"9f1c…","t":"call","id":3,"name":"get_user","arguments":{"id":7}}
```

The engine writes it when the program calls `tools.<name>(args)`. One call is in flight at a time: the engine queues the next calls and sends one after the result of the one before. The host reads a call line with one fixed pattern (token, type, id, name, then the arguments as raw JSON) and decodes the arguments with `Json::decodeArguments` (rule 5.2).

### `log`

```json
{"n":"9f1c…","t":"log","line":"a 1 {\"b\":[2]}"}
```

One line for each `console.log`, `info`, `warn`, `error` or `debug` call.

### `done` (the last message)

```json
{"n":"9f1c…","t":"done","ok":true,"json":"{\"id\":7}","noValue":false,"error":null,"toolCalls":1,"stats":{"engineMs":0.7,"memoryPeakBytes":440264,"peakRssKb":1650}}
{"n":"9f1c…","t":"done","ok":false,"json":null,"noValue":false,"error":{"type":"runtime","message":"TypeError: cannot read property 'name' of null","line":1,"column":24},"toolCalls":0,"stdinClosed":false,"stats":{…}}
```

- `json` is the exact JSON text of the result. `noValue` is true when the program returned `undefined` or nothing (rule 6.4).
- `error.type` is one of `syntax`, `runtime`, `tool`, `limit`, `unsupported`.
- `stdinClosed` is true when stdin ended while a call waited for its result. That includes the calls that a limit sends before the end (rule 4.7). The replay bridge of the sandbox runner uses it to start the next round.
- After `done` the engine exits with code 0.

The engine has a watchdog thread. When the main thread has not sent `done` 40 ms after the deadline (native code that does not poll the interrupt), it sends `done` with a `limit` error and `"stats":{"watchdog":1}`, and ends the process. A lock on stdout keeps its line and the main thread's lines apart.

## Input from files

The sandbox runner's mailbox and replay bridges cannot always hold a pipe to the engine. Two flags put the same input on fd 0 before the engine reads its first line, so the seccomp filter (read fd 0 only) does not change.

| Flag | fd 0 | Used by |
|---|---|---|
| `--input <file>` | the file; at its end the engine sees EOF | replay: the run message and the result lines of earlier rounds |
| `--inbox <prefix>` | a pipe that a relay fills from `<prefix>0.in`, `<prefix>1.in`, … in order | mailbox: one exec for the whole run |

Rules of `--inbox`: one line in each file; the relay takes a file only when it ends with `\n`; `<prefix>end` ends the input; the relay removes each file after it read it, reaps the engine and exits with its status; the engine gets `PR_SET_PDEATHSIG` (SIGKILL). The relay runs without the seccomp filter and reads only `<prefix>N.in` and `<prefix>end`. The relay and the engine make no core dump: both have `RLIMIT_CORE` 0 and `PR_SET_DUMPABLE` 0 from the start of `main`, before any input file is read (the engine also without a flag, before the run message).

## Why the host can trust the lines

1. **No path from the program to raw stdout.** The engine has no quickjs-libc, no module loader and no `print`. Program output reaches stdout only as a JSON `log` message. A program that logs `"x\n{\"t\":\"done\",…}"` makes one `log` message.
2. **Every engine line carries the run token.** The token is sent only on stdin, held by the native side, and never in reach of JavaScript. A line without the right token: `lost` after `ready` (rule 11.3).

The host also treats the engine as untrusted: it counts tool calls and output itself, checks the line cap, estimates the PHP cost of a line before `json_decode`, keeps its own deadline, and kills the process at deadline + 800 ms.

## Host limits on itself

| Rule | Why |
|---|---|
| Before `json_decode`, estimate the PHP memory of the line (`Session::decodeCost`). Over 32 MiB or over the free part of `memory_limit` minus 8 MiB: `limit`. | A 4 MB line of `[[1],[1],…]` takes about 234 MB of PHP arrays. |
| No tool call starts after the deadline (rule 8.3). The check runs before each call. | A burst of calls in one chunk would run past `timeoutMs`. |
| Backpressure: the host reads the next line only while the results that the engine has not read are under 4 MiB; waiting lines are capped at 16 MiB. Results go out in 64 KiB chunks. | Unread results would fill the host. |
| Empty environment, argv array (no shell), a new private working directory (mode 0500) for each run, removed after it. | Nothing of the host reaches the engine. |

## Errors and exit

| Situation | Result |
|---|---|
| `done` received | `RunResult` from it, after the host's own checks |
| Host deadline passes | kill (SIGKILL), `limit`: "Time limit exceeded: …" |
| SIGXCPU (CPU rlimit), or exit code 152 from a container | `limit`, time |
| Stop after `ready`, stderr says "out of memory" or "memory allocation of N bytes failed" | `limit`, memory |
| Any other stop after `ready`, a line without the token, bad JSON | `RunnerUnavailable(lost)` with the tool calls that ran |
| Stop before `ready`, or no `ready` within `start_timeout_ms` | `RunnerUnavailable(unreachable)` |
| Protocol mismatch, no seccomp layer, `done` before `ready` | `RunnerUnavailable(misconfigured)` |
| Line over the cap, a decode that the host cannot afford | `limit` |
| The bridge throws something other than `ToolCallFailed` (`RunAborted` included) | the host kills the engine and throws it again (rules 4.8, 12.6) |
