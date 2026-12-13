//! Input transports for hosts that cannot write to the engine's stdin.
//!
//! The default is stdin (PROTOCOL.md). A sandbox `exec()` (laravel/ai PR 1100)
//! has no stdin, so two flags give the engine its input from files. Both put
//! the input on fd 0 before anything else runs, so the rest of the engine, its
//! seccomp filter included, is the same as with stdin:
//!
//! - `--input <file>`: fd 0 reads the file. For replay: the run message and
//!   the journal results are in one file; at its end the engine sees EOF.
//! - `--inbox <prefix>`: fd 0 is a pipe. A relay process, forked before the
//!   engine reads anything, copies `<prefix>0.in`, `<prefix>1.in`, ... into
//!   the pipe, in order. It waits for each file until the file ends with `\n`
//!   (a writer that is not atomic leaves a file without it). A file
//!   `<prefix>end` ends the input (EOF). The prefix is a directory with a
//!   trailing `/`, or a file name prefix such as `/workspace/cm-1f2e.`, so
//!   that the host needs no mkdir before the first file. The relay is the
//!   parent process and the engine its child: the relay has no JavaScript,
//!   parses nothing, holds no stdout or stderr, reaps the engine and exits
//!   with its status. Neither process makes a core (sandbox::no_core). The
//!   engine dies with the relay (PR_SET_PDEATHSIG). So a
//!   sandbox exec ends when the engine ends, and leaves no zombie even when
//!   PID 1 of the sandbox does not reap (`sleep infinity`).
//!
//! One line in each `.in` file: a prefix of a one-line file that ends with
//! `\n` is the whole file. The relay removes each file after it reads it.

use std::time::{Duration, Instant};

pub fn apply(args: &[String]) -> Result<Option<&'static str>, String> {
    let value = |flag: &str| -> Result<Option<String>, String> {
        match args.iter().position(|a| a == flag) {
            None => Ok(None),
            Some(i) => args.get(i + 1).cloned().map(Some).ok_or_else(|| format!("{flag} needs a value")),
        }
    };
    let input = value("--input")?;
    let inbox = value("--inbox")?;
    match (input, inbox) {
        (Some(_), Some(_)) => Err("use --input or --inbox, not both".into()),
        (Some(file), None) => input_file(&file).map(|_| Some("input")),
        (None, Some(dir)) => inbox_relay(&dir).map(|_| Some("inbox")),
        (None, None) => Ok(None),
    }
}

fn cstring(s: &str) -> Result<std::ffi::CString, String> {
    std::ffi::CString::new(s).map_err(|_| "path holds a NUL byte".to_string())
}

fn input_file(path: &str) -> Result<(), String> {
    let c = cstring(path)?;
    unsafe {
        let fd = libc::open(c.as_ptr(), libc::O_RDONLY | libc::O_CLOEXEC | libc::O_NOFOLLOW);
        if fd < 0 {
            return Err(format!("cannot open {path}: {}", std::io::Error::last_os_error()));
        }
        if libc::dup2(fd, 0) < 0 {
            return Err(format!("dup2 failed: {}", std::io::Error::last_os_error()));
        }
        libc::close(fd);
    }
    Ok(())
}

fn inbox_relay(dir: &str) -> Result<(), String> {
    if dir.is_empty() {
        return Err("--inbox needs a path prefix".into());
    }
    let mut fds = [0 as libc::c_int; 2];
    unsafe {
        if libc::pipe2(fds.as_mut_ptr(), libc::O_CLOEXEC) != 0 {
            return Err(format!("pipe failed: {}", std::io::Error::last_os_error()));
        }
        let relay_pid = libc::getpid();
        let pid = libc::fork();
        if pid < 0 {
            return Err(format!("fork failed: {}", std::io::Error::last_os_error()));
        }
        if pid == 0 {
            // The child is the engine. It dies with the relay, so it never outlives the exec.
            libc::prctl(libc::PR_SET_PDEATHSIG, libc::SIGKILL as libc::c_ulong, 0, 0, 0);
            if libc::getppid() != relay_pid {
                libc::_exit(2);
            }
            libc::close(fds[1]);
            if libc::dup2(fds[0], 0) < 0 {
                return Err(format!("dup2 failed: {}", std::io::Error::last_os_error()));
            }
            libc::close(fds[0]);
            return Ok(());
        }
        // The parent is the relay: it feeds the pipe, reaps the engine (so a
        // sandbox whose PID 1 does not reap keeps no zombie), and exits with
        // the engine's status. It holds no stdout or stderr. It copies tool results, so it makes
        // no core: main set RLIMIT_CORE 0 and PR_SET_DUMPABLE 0 before the fork, and the relay
        // sets them again here, before it reads any input file.
        if crate::sandbox::no_core().is_err() {
            libc::kill(pid, libc::SIGKILL);
            libc::_exit(2);
        }
        libc::close(fds[0]);
        libc::close(0);
        libc::close(1);
        libc::close(2);
        libc::prctl(libc::PR_SET_NO_NEW_PRIVS, 1, 0, 0, 0);
        relay(dir, fds[1], pid);
    }
}

/// The relay loop. Never returns.
fn relay(dir: &str, out: libc::c_int, engine: libc::pid_t) -> ! {
    let end = format!("{dir}end");
    let started = Instant::now();
    let mut last = Instant::now();
    let mut n: u64 = 0;
    let mut open = true;
    loop {
        if let Some(code) = reaped(engine, false) {
            unsafe { libc::_exit(code) };
        }
        if open {
            let path = format!("{dir}{n}.in");
            if let Ok(bytes) = std::fs::read(&path) {
                if bytes.last() == Some(&b'\n') {
                    // Remove the file once it is read, so that the files of one run
                    // never hold more than the results the engine has not read yet
                    // (a size-capped workspace). Fails on a read-only inbox (bind
                    // mode): there the host removes the files after the run.
                    let _ = std::fs::remove_file(&path);
                    if !write_all(out, &bytes) {
                        open = false; // the engine closed its stdin; wait for it to exit
                    }
                    n += 1;
                    last = Instant::now();
                    continue;
                }
            }
            if std::path::Path::new(&end).exists() || started.elapsed() > Duration::from_secs(3600) {
                unsafe { libc::close(out) };
                open = false;
            }
        }
        if !open {
            let code = reaped(engine, true).unwrap_or(1);
            unsafe { libc::_exit(code) };
        }
        // Poll fast just after a file, slower when the host takes its time
        // (a slow tool): 10 kHz for 20 ms, 1 kHz up to 1 s, then 100 Hz.
        let idle = last.elapsed();
        let pause = if idle < Duration::from_millis(20) {
            100
        } else if idle < Duration::from_secs(1) {
            1000
        } else {
            10_000
        };
        std::thread::sleep(Duration::from_micros(pause));
    }
}

/// The exit status of the engine as a shell reports it, once it ended.
fn reaped(pid: libc::pid_t, block: bool) -> Option<i32> {
    let mut status: libc::c_int = 0;
    loop {
        let r = unsafe { libc::waitpid(pid, &mut status, if block { 0 } else { libc::WNOHANG }) };
        if r == pid {
            break;
        }
        if r < 0 && std::io::Error::last_os_error().kind() == std::io::ErrorKind::Interrupted {
            continue;
        }
        return if r < 0 { Some(1) } else { None };
    }
    if libc::WIFEXITED(status) {
        Some(libc::WEXITSTATUS(status))
    } else if libc::WIFSIGNALED(status) {
        Some(128 + libc::WTERMSIG(status))
    } else {
        None
    }
}

fn write_all(fd: libc::c_int, mut bytes: &[u8]) -> bool {
    while !bytes.is_empty() {
        let n = unsafe { libc::write(fd, bytes.as_ptr().cast(), bytes.len()) };
        if n < 0 {
            if std::io::Error::last_os_error().kind() == std::io::ErrorKind::Interrupted {
                continue;
            }
            return false;
        }
        bytes = &bytes[n as usize..];
    }
    true
}
