# rquickjs-sys 0.15.0 with the codemode patches

A copy of the crate `rquickjs-sys` 0.15.0 (QuickJS-ng 0.18.0, MIT, see
`quickjs/LICENSE`), with only the files that the build needs. `Cargo.toml` of
the engine uses it through `[patch.crates-io]`. Only `quickjs/quickjs.c` is
changed; `codemode.patch` is the full diff against the crate.

Each patch makes QuickJS give the outcome of node 26 where SPEC.md asks for
it. Search `codemode` in quickjs.c to find them.

| Patch | Rule | What it does |
|---|---|---|
| String length | 7.4 (F06) | `JS_STRING_LEN_MAX` is `2^29 - 24`, the V8 limit. Concatenation and `repeat` past it throw a catchable `RangeError: Invalid string length` (QuickJS threw an uncatchable `InternalError: string too long`). |
| Array length | 7.4 (F10) | The text of the array length `RangeError` is `Invalid array length`, as in V8. The harness knows the engine errors only by the V8 text. |
| Spread arguments | 8.7 (F05) | A call with more than `2^19` arguments throws the stack overflow `RangeError` (QuickJS: a `RangeError` at 65535). node takes 200000 and overflows at 1000000. |
| ArrayBuffer | 8.6 (F11) | An `ArrayBuffer` or a resize above `INT32_MAX` bytes sets the memory flag of the engine (`codemode_memory_exceeded`), so the run ends with the memory limit and not a `RangeError`. |
| Own `stack` | 13.4 (F03) | An error gets an own data property `stack` (writable, configurable, first own key: `stack`, `message`, `cause`), as in V8. `Error.prototype.stack` (an accessor in QuickJS) is gone; the harness deletes it. |
| Math hook | 13.11 (F02) | Each Math function and the `**` operator call `codemode_math` when it is set. The engine sets it to `src/v8math.rs`: the V8 code (`vendor/v8-ieee754`) and the glibc pow (`vendor/arm-pow`). |
| Math.hypot | 13.11 | The V8 algorithm (`math.tq`): ToNumber of every argument first, Infinity before NaN, scale by the largest value, Kahan sum. |
| toString(radix) | 13.11 | `Number.prototype.toString(radix)` for a radix other than 10 is a port of V8 `DoubleToRadixCString` (`src/numbers/conversions.cc`). |

To update QuickJS-ng: copy the new crate, apply `codemode.patch` (fix the
hunks by hand where they do not apply), then run the package tests. The
conformance suite and the EngineTest samples (Math, sort) find a lost patch.

After an update, also make `MEMBER_PLAN` in `src/harness.js` again: build
the engine with the `MEMBER_PLAN` loop off and `fitMembers(false)` on, and
list for each owner of `Profile::BUILTIN_MEMBERS` the own names to delete
and to add. The conformance case `builtin-members` fails while the plan is
wrong.
