# codemode/runner-process

The process runner for code mode, contract 1 (`packages/codemode/SPEC.md`).

1. The model writes one JavaScript program that calls tools. This package runs it in a new child process for each run: the Rust engine `codemode-engine` 0.1.0 (QuickJS-ng 0.18.0 inside, about 1.7 MB).
2. Tool calls go from the program to your app over the child's stdin and stdout, as JSON lines (protocol 2, [PROTOCOL.md](PROTOCOL.md)). Your app runs each tool through a `ToolBridge` and sends the result back.
3. Only the return value and the `console` lines come back to the model.
4. The engine has no file, network, process or clock code that JavaScript can reach. Before the program runs it applies a seccomp filter and rlimits, and it refuses to run without them. This needs Linux: see "Platforms" and "The sandbox of the engine".

Driver name: `process`. Factory: `CodeMode\Process\ProcessRunnerFactory`.

Documentation: <https://codemode-laravel.meirdick.com/docs/>

## Install

You need PHP 8.2 or later, Linux x86_64, and the PHP extension curl for the download.

In a Laravel app with `codemode/laravel`:

```bash
composer require codemode/runner-process
php artisan codemode:install process     # runs vendor/bin/codemode-engine-install, runs `return 1`, then writes CODEMODE_RUNNER=process
```

**Run the install in each deploy.** The engine is a file in `vendor/codemode/runner-process/bin/`. A `composer install` in a new folder, a package upgrade or a deploy with a new `vendor/` removes it or leaves the engine of the old version, and `CODEMODE_RUNNER=process` stays: each run then gets `not_installed`. In each deploy, run `php artisan codemode:install process --no-interaction` after `composer install`. It downloads nothing when the engine of this version is in place.

Without Laravel, or by hand:

```bash
composer require codemode/runner-process
vendor/bin/codemode-engine-install
```

With no argument the script downloads the static musl engine of this version for this CPU from the release: `https://github.com/meirdick/codemode/releases/download/engine-v0.1.0/codemode-engine-x86_64-linux-musl` (`EngineChecksums::releaseUrl()`). It takes only a file whose SHA-256 is in `src/EngineChecksums.php`, checks that `--version` reports version 0.1.0 and protocol 2, and writes it to `bin/codemode-engine` of the package, where the runner looks. When a build of this version is there already, it downloads nothing. [DISTRIBUTION.md](DISTRIBUTION.md) has the rules (https only, timeouts, size limit, no partial file, also after Ctrl-C or SIGTERM when PHP has pcntl).

| Argument | Does |
|---|---|
| `--from=<path>` | Takes a local file, for example a build of your own (below). |
| `--url=<base url>`, or the env `CODEMODE_ENGINE_URL` | Downloads `<base url>/<asset name>` in place of the release, for example from a mirror. The base holds the asset file directly, for example `https://mirror.example/engine-v0.1.0` for `https://mirror.example/engine-v0.1.0/codemode-engine-x86_64-linux-musl`. It is not the root of the releases. |
| `--to=<path>` | Writes the engine to another path. The runner then needs the config key `binary` (in Laravel: `CODEMODE_PROCESS_BINARY`) with the absolute path. |

In Laravel, give the arguments after `--`: `php artisan codemode:install process -- --from=<path>`. With `--to=<path>`, `codemode:install` writes `CODEMODE_PROCESS_BINARY=<absolute path>` to the env file; a relative path is taken from the app root. With no `--to` and a `CODEMODE_PROCESS_BINARY` that is set: with `--from` or `--url` it installs the engine at that path; with no arguments it runs no script and only checks that engine (it can be a build of your own). A line `CODEMODE_ENGINE_URL=<base url>` in the env file of the app also reaches the script: Laravel puts the lines of the env file in the environment of the command.

**If an engine version has no release, the download gets HTTP 404.** The script then says so and gives the commands to build the engine and install it with `--from`. The Composer package has no engine source (`engine-rust/` is not in the archive). The source is in the folder `packages/runner-process/engine-rust` of https://github.com/meirdick/codemode, at the tag of the engine version:

```bash
git clone --branch engine-v0.1.0 https://github.com/meirdick/codemode ../codemode
../codemode/packages/runner-process/engine-rust/build.sh --musl     # ../codemode/packages/runner-process/bin/codemode-engine-musl, static, for any Linux x86_64
../codemode/packages/runner-process/engine-rust/build.sh            # ../codemode/packages/runner-process/bin/codemode-engine, glibc
vendor/bin/codemode-engine-install --from=../codemode/packages/runner-process/bin/codemode-engine-musl
```

The build needs `cargo` and `gcc` (the C compiler and the linker of Rust); the static build also needs the Rust target (`rustup target add x86_64-unknown-linux-musl`) and `zig`. The 404 text of the script names them too. gcc builds the pow of glibc in both builds (`engine-rust/vendor/arm-pow`, rule 13.11). In a clone of the repository, the 404 text names the `engine-rust/build.sh` of that clone. The build script works from any directory. Cargo builds in `${XDG_CACHE_HOME:-~/.cache}/codemode/engine-target` (about 100 MB per target), not in `vendor/`; set `CARGO_TARGET_DIR` for another place. The build uses the crate versions of `Cargo.lock` and downloads only the crates that Cargo has not cached.

The build prints the SHA-256 and its line for `src/EngineChecksums.php`. A build on another machine or from other sources can have another hash, and the install script refuses it until `src/EngineChecksums.php` lists it. Then run the engine without the script: put the path in the config key `binary`.

## Platforms

| Platform | Process runner | Notes |
|---|---|---|
| Linux x86_64 (server, VM, container) | yes | The install script takes the static musl build, which runs on any Linux x86_64 C library. seccomp needs no root and no user namespace. |
| Linux aarch64 (arm64) | no build yet | The source builds for it, but the seccomp filter is not yet tested on a real ARM machine ([DISTRIBUTION.md](DISTRIBUTION.md), "aarch64"). The factory gives `misconfigured` unless the key `binary` names an engine that you built. |
| Linux on another CPU | no | As for aarch64. |
| macOS, Windows | no | The sandbox of the engine is a Linux seccomp filter. The factory gives `misconfigured`, and `ProcessRunner::run()` refuses to run on any OS other than Linux. |
| Linux x86_64 under CPU emulation (qemu-user) | no | qemu-user has no seccomp, so the engine refuses to start (`unreachable`). |

Where the process runner does not work, use the interpreter runner (pure PHP) or the Cloudflare runner (remote). The workerd runner and the sandbox runner are tested only on Linux x86_64. The install script and the factory say this with the name of the OS and the CPU, for example `codemode-engine 0.1.0 has no build for macOS aarch64.`

## The sandbox of the engine

What it does (`engine-rust/src/sandbox.rs`, `src/Exchange.php`), before the engine sends `ready`:

- The host starts the engine with an argv array (no shell), an empty environment, and (by default) a new private working directory for each run.
- The engine sets `RLIMIT_CORE` 0 and `PR_SET_DUMPABLE` 0 on its first lines: no core file, and no ptrace or `/proc/<pid>/mem` from other processes of the user.
- It closes every file descriptor above 2 (`close_range`).
- rlimits: 3 open files, no new processes, CPU seconds (the timeout rounded up, plus 1), address space 2 x `maxMemoryBytes` + 256 MiB.
- A seccomp filter for every thread, with `no_new_privs`. It allows `read` on fd 0, `write` on fd 1 and 2, `writev` on fd 2, `mmap` and `mprotect` without `PROT_EXEC`, `munmap`, `mremap`, `brk`, `madvise`, `futex`, `clock_gettime`, `nanosleep`, `clock_nanosleep`, `getrandom`, `getrusage`, the signal calls `rt_sigreturn`, `rt_sigprocmask` and `sigaltstack`, the calls of `abort()` (`getpid`, `gettid`, and `tgkill` only to the engine's own PID), `sched_yield`, and exit. Every other system call fails with `EPERM`: no `open`, no `socket`, no `execve`, no `clone` or `fork`, no signal to another process (`kill`, `tkill`, `pidfd_send_signal`).
- It fails closed: when a layer cannot be applied, the engine exits with code 2 before `ready`, and the host also refuses an engine whose `ready` does not name `seccomp` (`misconfigured`).

What it does not do:

- It is not a virtual machine and not a container. The engine runs as the user of the PHP process, on the host kernel. A bug in the kernel that the allowed system calls reach is a way out.
- It uses no namespaces: the file system, the network and the other processes are there, the engine only cannot open, connect or signal them through the filter (`EngineTest` checks `tgkill` to the parent process). A bug in QuickJS can give an attacker code in the engine process. That code can do what the filter allows: read its own memory (the run message and the tool results of this run), write to stdout and stderr, use CPU and memory up to the limits, and send messages to the host. The host treats the engine as untrusted: it checks the run token and the limits again, so such code can call only the tools that the program could call.
- No sandbox on macOS or Windows, and none under qemu-user. The runner refuses those cases; it does not run without the filter.
- It does not stop a tool that the program calls: tools run in your PHP process with its permissions.

[ATTACKS.md](ATTACKS.md) lists the attacks and their tests.

## Use

```php
use CodeMode\Limits;
use CodeMode\Process\ProcessRunnerFactory;

$runner = (new ProcessRunnerFactory)->make(['driver' => 'process']);

$result = $runner->run(
    'const user = await tools.get_user({ id: 7 }); return user.name;',
    $bridge,                                   // your CodeMode\Contracts\ToolBridge
    new Limits(timeoutMs: 5_000, maxToolCalls: 20),
);

$result->ok;       // false for any fault of the program
$result->json;     // the exact JSON text of the return value
$result->logs;     // console lines
$result->error;    // RunError: type, message for the model, line, column
```

Config keys of the `process` block (rule 12.13). These three keys are all; any other key throws `InvalidArgumentException`. A key with the value `null` takes its default, as an absent key does.

| Key | Default | Meaning |
|---|---|---|
| `driver` | `process` | |
| `start_timeout_ms` | 5000 | The bound of one start attempt: spawn to `ready`. Past it: `RunnerUnavailable(unreachable)`. With the one retry of rule 11.4, a start fault comes at most 2 x `start_timeout_ms` + 50 ms after the call of `run()`. In Laravel, the published `config/codemode.php` sets 2000, so 2000 applies there. |
| `binary` | `bin/codemode-engine` of this package | The absolute engine path. A path that is not absolute gives `RunnerUnavailable(misconfigured)`: it would name another file in each working directory (artisan runs in the app root, a web request in `public/`). |

## Faults

`run()` throws `RunnerUnavailable` (runner `process`) only for a fault of the runner. A fault of the program is a failed `RunResult`.

| Cause | Reason |
|---|---|
| No engine file at the path | `not_installed`, names `vendor/bin/codemode-engine-install` and, for Laravel, `php artisan codemode:install process --no-interaction` |
| The engine file is there and is not executable for this user | `misconfigured`, names `chmod 755 <path>` and the install command |
| The `binary` path is not absolute | `misconfigured` |
| The engine reports another protocol, or its `ready` does not name the `seccomp` layer, or it sends `done` before `ready` | `misconfigured`, names the install command |
| The engine does not start or does not send `ready` within `start_timeout_ms` (one retry after 20 to 50 ms, rule 11.4) | `unreachable` |
| The engine stops after `ready` with no tie to a limit of the run | `lost`, with the tool calls that ran |
| A configured working directory that is not empty, not owned by this user, or writable by others | `misconfigured` |

An engine that stops after `ready` gives `limit` only when the stop ties to a limit of the run: the host deadline (timeoutMs + 800 ms), the CPU rlimit (the kernel sends SIGXCPU; the engine exits with 152), or "out of memory" on stderr (rule 11.3). A SIGXCPU that another process sends is no limit of the run: the engine exits with 70 and the host gives `lost`.

A tool result that is not JSON data (`NAN`, `INF`, a resource, an object other than `stdClass`, a cycle) is a fault of the host app, not of the program: `Json::encode()` throws `InvalidArgumentException`, the runner stops the engine, and the exception leaves `run()` (rule 5.3).

## Fixed caps of this runner

These are not config keys.

| Cap | Value | Past it |
|---|---|---|
| Line, both directions | 4 MiB | `limit` (rule 8.8) |
| PHP decode of one engine line (estimate) | 32 MiB, and within `memory_limit` minus 8 MiB | `limit` |
| JavaScript stack | 2 MiB (`maxStackBytes`, rule 12.8) | `limit` |
| Kill after the deadline | 800 ms (rule 8.3 allows 1000) | `limit`, time |
| stderr kept | 8 KiB | the rest is dropped |

## Local limits

- Intl and the locale methods (rule 13.9): the node 26 text for the locales `en-US`, `en-GB`, `en-CA` and `en`, for UTC, and for seven zones with fixed rules: America/New_York (and Toronto), Chicago, Los_Angeles for 2007 to 2099, Europe/London and Paris for 1996 to 2099, Asia/Tokyo for 1952 to 2099. Anything else is `unsupported`, never another value. `localeCompare` is `unsupported` for text outside ASCII and for the `numeric` option.
- A lone UTF-16 surrogate becomes U+FFFD in results, logs and tool arguments (rule 5.6).
- The built-ins have the own names of node 26 (rule 13.4). A member that node has and QuickJS lacks ends the run with `unsupported` at any access, for example `RegExp.$1` and the other legacy RegExp statics, `Function.prototype.caller` and `arguments`, and `Date.prototype.toTemporalInstant` (as `Temporal`).
- `Math` functions, `**` and `toString(radix)` give the doubles of node 26 (rule 13.11): the V8 fdlibm code, and for `pow` the glibc code that node calls, in its FMA or generic build as the CPU of the host picks. `sort` and `toSorted` are the V8 TimSort with the same comparator calls (rule 13.10). `TypedArray.prototype.sort` with a comparator is the one of QuickJS.
- Engine caps with the V8 outcome: a string of at most 2^29 - 24 code units (`RangeError: Invalid string length`); a call with at most 2^19 arguments (then the stack overflow `RangeError`; node takes 200000); an `ArrayBuffer` of more than 2^31 - 1 bytes is the memory limit.
- The source is read before the program starts, inside the run's limits: a source too large to tokenize within `maxMemoryBytes` ends the run with the memory limit (about 3 MB at the default 64 MiB).
- Linux x86_64 only (see "Platforms"). The checksum list has the glibc and the static musl build for it.

What this runner cannot enforce: a tool that runs past the deadline (the host cannot stop a running PHP tool; the run ends with `limit` when it returns), and memory outside the QuickJS heap beyond `RLIMIT_AS` (2 x `maxMemoryBytes` + 256 MiB).

## Tests and numbers

```bash
composer install
vendor/bin/pest                 # Conformance, Feature and Attack suites
php bench/timing.php 200        # median and p95, trivial and 10 calls
```

The conformance suite runs every case of `ConformanceCases::all()` on the glibc and the static musl build: 350 of 350 (175 cases on each build) in the last run. The corpus of the project (770 model-written programs against the version 1 reference) gave on each build: same 749, unsupported 21, different 0. Each `unsupported` outcome is outside the Intl subset (a zone such as Asia/Singapore, or the option `timeZoneName`).

The suite needs both builds in `bin/`, with their SHA-256 in `src/EngineChecksums.php` (a build of your own: pin it with `engine-rust/build.sh --pin bin/codemode-engine bin/codemode-engine-musl`; for a release: the release files, see DISTRIBUTION.md, "Release order"), node 26 (the Intl, date, Math and sort comparisons), python3 (the fake engines and the local release server of `DownloadTest`) and the PHP extensions curl, posix and pcntl. Run it with a core limit of 1 byte: `prlimit --core=1:1 vendor/bin/pest`.

More: [PROTOCOL.md](PROTOCOL.md) (the wire format), [ATTACKS.md](ATTACKS.md) (attacks and what holds), [DISTRIBUTION.md](DISTRIBUTION.md) (how the binary reaches users).
