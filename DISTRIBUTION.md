# Distribution: a native engine in a Composer package

The process runner and the sandbox runner need the Rust engine `codemode-engine`. Composer does not ship binaries (rule 15.5). This page says how the engine reaches a host, and how the owner releases it.

## Version 0.2.0

- The engine version is 0.2.0. The release tag is `engine-v0.2.0`. The protocol is 3.
- `engine-rust/` holds the source. `engine-rust/build.sh` builds the glibc engine; `--musl` builds the static one. Each build prints its SHA-256, `--version`, and its line for `src/EngineChecksums.php`.
- The Composer package has no `engine-rust/`, `ci/`, `tests/`, `bench/`, `corpus/` or this file: `.gitattributes` marks them `export-ignore`, so the archive that Packagist serves leaves them out. A build from source uses a clone of the repository at the tag `engine-v0.2.0`. The 404 text of the install script names the clone command when the package has no `engine-rust/`.
- `src/EngineChecksums.php` holds `VERSION` (0.2.0), `PROTOCOL` (3), `RELEASE_BASE`, and the SHA-256 of each build of this version: `codemode-engine-x86_64-linux-gnu` and `codemode-engine-x86_64-linux-musl`. **The hashes pinned now are of the release assets of the tag `engine-v0.2.0`** (built by the release job on 2026-12-17, with a build provenance attestation). A local build has other hashes: the glibc build holds the path of the source folder, and another toolchain gives other bytes. So the suite needs the release files in `bin/` (see "Release order", step 6).
- The release assets come from the job of the tag `engine-v0.2.0`. For a version with no release yet, the download of the install script gets HTTP 404 and says how to build the engine and use `--from`.

## The release URL

```
<RELEASE_BASE>/engine-v<VERSION>/codemode-engine-<cpu>-linux-musl
RELEASE_BASE = https://github.com/meirdick/codemode/releases/download
```

`RELEASE_BASE` is a constant in `src/EngineChecksums.php`, the one place of the base. The release is on the repository `meirdick/codemode`. When the repository changes, change `RELEASE_BASE` (it must be https), and run the release job in the new repository. `tests/Feature/DownloadTest.php` states the value, so a change of the base also changes that test.

## The install script

`vendor/bin/codemode-engine-install [--from=<path>] [--url=<base url>] [--to=<path>]`. The work is in `src/EngineInstaller.php`. The script needs no Composer autoloader.

| Source | When |
|---|---|
| The release URL of this version (above) | No `--from` and no `--url`. |
| `<base url>/<asset name>` | `--url=<base url>`, or the env `CODEMODE_ENGINE_URL`. `--url` wins. http or https. |
| A local file | `--from=<path>`. |

The target is `bin/codemode-engine` of the package (where `ProcessRunner` looks), or `--to`.

Rules:

1. A platform with no build fails first, with a text that names the OS and the CPU, the builds of this version, and the runners that work there (`Platform::noBuild()`).
2. When the target holds a build of this version (its SHA-256 is in the list) and can run, the script downloads nothing.
3. The default URL must be https. A redirect is followed only to https, at most 5 times, also from `--url`.
4. Timeouts: 10 s to connect, 120 s for the whole download with its redirects. Size limit: 16 MiB, checked against `Content-Length` and against the bytes that come.
5. The file goes to a new file in the target folder (`.codemode-engine-<random>.part`, mode 600). Its SHA-256 must be in the list (for a download: the hash of the asset of this platform) before the file gets an execute bit or its final name.
6. Then the script runs `<file> --version` (an argv array, no shell, an empty environment) and checks the version and protocol 3. Then it renames the file to the target.
7. After any failure, no file of the script stays. When PHP has pcntl, this is also true for SIGINT (Ctrl-C), SIGTERM and SIGHUP: the handler removes the temporary file, and the script then stops with that signal. A temporary file that SIGKILL left is removed by a later run of the script in the same folder when it has not changed for 10 minutes (`STALE_SECONDS`); a newer one can belong to a script that still runs, so it stays.
8. A download needs the PHP extension curl. `--from` needs no extension.

Each failure has its own text: no asset (HTTP 404: this version has no release asset yet, with the `build.sh` and `--from` commands), no network (cannot connect, with the host), a wrong hash (both hashes), a file too large, a body that ended early, a timeout, a redirect that is not https, a target folder that cannot be written, a platform with no build.

The tests (`tests/Feature/DownloadTest.php`) run the installer against a local HTTP server on a free port (`tests/fixtures/release-server.py`). They point the default base at it through the constructor of `EngineInstaller` (`releaseBase`, `loopbackHttp`). The script has no argument and no env variable for this, so a user cannot turn it on by accident. `loopbackHttp` allows http only for 127.0.0.1, ::1 or localhost, and only for the first request: a redirect is still https only.

## Why the checksum list is in the package source

An attacker who can replace a release asset cannot also change the code that Composer installed from Packagist. A `SHA256SUMS` file next to the assets gives no such guarantee. So the package is tagged after the engine, with the hashes of the released files in its source.

## Release order

1. Set the version in `engine-rust/Cargo.toml`, `engine-rust/Cargo.lock` and `EngineChecksums::VERSION`, and the version text in `PROTOCOL.md`. `tests/Feature/ReleaseTest.php` fails when one of them differs.
2. Tag the engine: `git tag engine-v<version>` on that commit, and push the tag.
3. The job `.github/workflows/engine.yml` runs. For x86_64 and aarch64, each on a GitHub-hosted runner of that CPU:
   - `build` builds the glibc and the static musl engine, runs the engine tests (`--sandbox-selftest`, the date and Intl comparisons with node), prints the lines for `src/EngineChecksums.php`, and keeps the files. No Composer code runs in this job, so a dev dependency cannot change the files that are released.
   - `suite` installs the files of `build` into `bin/` with the install script, pins their hashes in its workspace only, and runs the PHP suite of the package. The seccomp tests, `tests/Attack/`, `EngineTest` and `NoCoreTest` must run: a skipped one fails the leg (`ci/require-run.php`). Then it notes the SHA-256 of the files that it tested.

   Then the job `release` takes the files of each CPU whose suite passed, checks that they are the bytes that the suite tested, makes a build provenance attestation for each file, uploads the files that are not on the GitHub release of the tag yet (`ci/release-upload.sh`), and prints the lines for `src/EngineChecksums.php` in the job summary. A CPU whose build or suite fails uploads nothing. A re-run of the job (for example "Re-run failed jobs" after the aarch64 leg failed) uploads only the missing files; a file on the release with another SHA-256 stops the upload.
4. Put the printed x86_64 lines into `SHA256` of `src/EngineChecksums.php`. Put no aarch64 line before the checks of "aarch64" below are done. To pin from downloaded files: `engine-rust/build.sh --pin <file>...` (it reads the CPU and the C library from the ELF header).
5. Download the release files and check them: `gh release download engine-v<version> --pattern 'codemode-engine-<cpu>-linux-*' --dir <folder>`, then `gh attestation verify <folder>/<file> --repo <owner>/<repository>` for each file.
6. Put the release files into `bin/`, in place of the local build (a local build has other hashes, so the suite fails with it after step 4): `php bin/codemode-engine-install --from=<folder>/codemode-engine-<cpu>-linux-gnu --to=bin/codemode-engine` and `php bin/codemode-engine-install --from=<folder>/codemode-engine-<cpu>-linux-musl --to=bin/codemode-engine-musl`. The script refuses a file whose SHA-256 is not pinned, so this also checks step 4.
7. Run the suite with the release files: `prlimit --core=1:1 vendor/bin/pest`. It must pass. Then run `vendor/bin/codemode-engine-install` with no `--from` on a clean Linux x86_64 host.
8. Then tag the package (`v<version>`). The engine files of a version never change after this step; a fix is a new engine version.

The job cannot run on this machine: it needs GitHub Actions, a GitHub repository and a pushed tag. It was checked with a YAML parser, `bash -n` on each `run` block, and a local run of the `run` blocks that need no GitHub service (in a copy of the package, with engines of another build as stand-in release files). `tests/Feature/CiTest.php` runs `ci/release-upload.sh` with a fake `gh`, and `ci/require-run.php`. actionlint is not installed here. Open points for the first run: `sudo loginctl enable-linger` must give a systemd user manager on the runner (else the seccomp fail-closed test skips, and `ci/require-run.php` fails the leg), and the ARM runner and attestations must be available to the repository.

## Scripts

| Command | Does |
|---|---|
| `engine-rust/build.sh` | glibc build for this CPU, to `bin/codemode-engine` |
| `engine-rust/build.sh --musl` | static musl build for this CPU, to `bin/codemode-engine-musl` |
| `engine-rust/build.sh --musl --arch=aarch64` | a cross build on x86_64 with `cargo-zigbuild`, to `bin/codemode-engine-aarch64-musl`. vendor/arm-pow is then built with `zig cc`, not gcc: good for a test build, not for a release |
| `engine-rust/build.sh --checksums <file>...` | prints the `SHA256` lines of built files; no build |
| `engine-rust/build.sh --pin <file>...` | writes those lines into `src/EngineChecksums.php` (`CODEMODE_CHECKSUMS_PHP` names another file) |
| `ci/release-upload.sh <tag> <file>...` | for `engine.yml`: uploads the files that are not on the release; a file on it with the same SHA-256 is skipped, one with another SHA-256 stops the script before any upload |
| `php ci/require-run.php <junit.xml> <pattern>...` | for `engine.yml`: fails when a test whose name or file holds a pattern was skipped or failed, or when no test matches |

A build copies the file next to the target and then renames it, so a process that runs the old engine keeps it.

## What each host needs

| Host | Engine build | Notes |
|---|---|---|
| Linux x86_64, server or container | yes (glibc and static musl) | seccomp needs no root and no user namespace. The install script takes the static musl build. |
| Linux aarch64 | no | The source builds for it (since 0.1.0) and passes the conformance cases under qemu-user, but seccomp is not checked there. See "aarch64". |
| Linux, another CPU | no | |
| macOS, Windows | no | The engine has its sandbox only on Linux. The factory gives `misconfigured` with the platform; `ProcessRunner::run()` refuses on any OS other than Linux. Use the interpreter runner or the Cloudflare runner. |
| Linux x86_64 under CPU emulation (qemu-user, for example an amd64 container on an ARM host) | no | qemu-user has no seccomp (ENOSYS). The engine then exits before `ready` (it fails closed), so the runner gives `unreachable`. |
| Shared hosting with `proc_open` disabled | no | Use a remote runner. |

## aarch64

State on 2026-12-13, from a cross build on x86_64 (`build.sh --musl --arch=aarch64`, cargo-zigbuild, `zig cc` for vendor/arm-pow) run with `/usr/bin/qemu-aarch64-static`:

- It builds with no x86_64 code in it: `build.rs` builds one pow (no FMA variant) on aarch64, and `src/v8math.rs` picks the FMA pow only on x86_64.
- `--version` prints `codemode-engine 0.1.0 protocol 2 quickjs-ng 0.18.0`.
- With `--no-sandbox`: 175 of 175 conformance cases pass; the Math sample (7200 values) and the sort sample of `engine-rust/tests` give the values of node 26 on x86_64.
- Without `--no-sandbox` the engine exits with code 2 before `ready`: `seccomp filter not applied: Function not implemented (os error 38)`. qemu-user has no seccomp, so nothing about the filter on aarch64 is checked.
- `--sandbox-selftest` now tries no blocked call when the sandbox is not applied (before, it ran `execve(/bin/sh)` under qemu). `ReleaseTest` checks this when qemu and the aarch64 build are on the machine.

On 2026-12-17 the aarch64 leg of `engine-v0.2.0` built both engines. The PHP suite failed `EngineTest` ("it gives the V8 double for each Math function") on both: the Math sample differs from node on that ARM runner by one unit in the last place (Math.sin and Math.asin in the recorded diff). The x86_64 leg passed. The release has the two x86_64 assets only.

That test took the expected texts from node on the same runner. Guess (not checked on ARM): node for arm64 itself gives other doubles, because its V8 is built with FMA contraction there, while the engine follows node on x86_64 (rule 13.11). Since 2026-12-18 the test on a CPU other than x86_64 compares with `tests/Fixtures/math-sample-x86_64.json.gz`, texts recorded with node 26.13.1 on x86_64 (seed 20261218, 300 inputs for each function). The next aarch64 run of `engine.yml` shows if the engine or the old reference was wrong.

No aarch64 hash is pinned, and Linux aarch64 is not a platform with a build. Before an aarch64 line goes into `EngineChecksums::SHA256`, a job on a real ARM machine must pass all of these (the aarch64 leg of `engine.yml` on `ubuntu-24.04-arm` runs them):

1. A native build with gcc for vendor/arm-pow (`build.sh` and `build.sh --musl` on the ARM machine), not `zig cc`.
2. `bin/codemode-engine --sandbox-selftest` and `bin/codemode-engine-musl --sandbox-selftest` print `layers: close-fds+rlimits+nodump+seccomp`, and a failure for open, socket, execve, clone, a write to fd 3, a read from fd 1, `mmap(PROT_EXEC)` and `tgkill(parent, 0)` (`EPERM`; the musl build shows the `mmap` failure as `ENOMEM`, as on x86_64), and `tgkill(self, 0) = 0`.
3. The full PHP suite of the package (`prlimit --core=1:1 vendor/bin/pest`) with the hashes of that build pinned in the job, and no skip of a required test (`ci/require-run.php`): the conformance cases on both builds, the attack suite (the seccomp, rlimit, SIGXCPU, SIGSEGV and memory attacks), `NoCoreTest`, and the node comparisons of `EngineTest` (Math against the aarch64 glibc pow of node, sort, dates, Intl). A syscall that the aarch64 C library or the Rust runtime uses and the filter blocks shows here as a run that fails.
4. `node engine-rust/tests/date-diff.mjs 300000` and `node engine-rust/tests/intl-diff.mjs` with 0 differences.
5. No core file on the machine after the suite.

Then pin the aarch64 line with `build.sh --pin` from the released file, and add Linux aarch64 to the platform tables of this page and of `README.md`. `EngineChecksums::assetFor()` and the install script take a CPU as soon as its musl line is in the list.

The sandbox image (`codemode/runner-sandbox`) is built from the installed engine: `vendor/bin/codemode-sandbox-image --build`.
