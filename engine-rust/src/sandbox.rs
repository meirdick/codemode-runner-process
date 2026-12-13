//! Defense in depth for the engine process, set up before any program runs.
//!
//! The first layer is that JavaScript has no path to I/O code at all. This
//! module adds kernel layers on Linux, so that a bug in QuickJS still cannot
//! open a file, a socket or a process:
//!   1. close every fd above 2,
//!   2. rlimits: no core, no new fds, no processes, CPU seconds (SIGXCPU at the
//!      soft limit, see on_sigxcpu), address space,
//!   3. PR_SET_DUMPABLE 0 (no ptrace, no /proc/<pid>/mem from other processes),
//!   4. a seccomp filter: read(0), write(1|2), memory calls without PROT_EXEC,
//!      exit, and a few calls that the Rust runtime and abort() use (tgkill only
//!      to this process).
//!      Every other syscall returns EPERM. The filter covers every thread
//!      (TSYNC), the watchdog thread included.
//!
//! It fails closed: if a layer cannot be applied, enter() returns an error
//! and the engine does not run the program.

/// No core dump, from the first line of main and in the --inbox relay: RLIMIT_CORE 0 and
/// PR_SET_DUMPABLE 0. A core is a copy of the process memory, and that memory can hold the run
/// message and tool results. With a core_pattern that is a pipe (systemd-coredump) the kernel
/// ignores a limit of 0, so PR_SET_DUMPABLE 0 is the layer that stops the core. A fork keeps both
/// (the relay and the engine of --inbox); an exec would reset the flag, and the engine does none.
/// enter() sets both again with its other layers.
#[cfg(target_os = "linux")]
pub fn no_core() -> Result<(), String> {
    unsafe {
        let zero = libc::rlimit { rlim_cur: 0, rlim_max: 0 };
        if libc::setrlimit(libc::RLIMIT_CORE, &zero) != 0 {
            return Err(format!("setrlimit(RLIMIT_CORE) failed: {}", std::io::Error::last_os_error()));
        }
        if libc::prctl(libc::PR_SET_DUMPABLE, 0, 0, 0, 0) != 0 {
            return Err(format!("PR_SET_DUMPABLE failed: {}", std::io::Error::last_os_error()));
        }
    }
    Ok(())
}

#[cfg(not(target_os = "linux"))]
pub fn no_core() -> Result<(), String> {
    Ok(())
}

#[cfg(target_os = "linux")]
pub fn enter(timeout_ms: u64, max_memory: usize) -> Result<String, String> {
    let mut layers = Vec::new();

    unsafe {
        // close_range(3, ~0, 0); on kernels before 5.9, close one by one.
        if libc::syscall(libc::SYS_close_range, 3u32, u32::MAX, 0u32) != 0 {
            for fd in 3..1024 {
                libc::close(fd);
            }
        }
        layers.push("close-fds");

        #[cfg(target_env = "gnu")]
        type Resource = libc::__rlimit_resource_t;
        #[cfg(not(target_env = "gnu"))]
        type Resource = libc::c_int;
        let set_soft = |res: Resource, soft: u64, hard: u64| {
            let lim = libc::rlimit { rlim_cur: soft as libc::rlim_t, rlim_max: hard as libc::rlim_t };
            libc::setrlimit(res, &lim) == 0
        };
        let set = |res: Resource, v: u64| set_soft(res, v, v);
        let cpu = timeout_ms.div_ceil(1000) + 1;
        // RLIMIT_CPU: the kernel sends SIGXCPU at the soft limit and SIGKILL at the hard one, so the
        // hard limit is one second above. on_sigxcpu tells the CPU limit from a SIGXCPU of another
        // process (rule 11.3: only a death that ties to a limit of this run is limit).
        let mut action: libc::sigaction = std::mem::zeroed();
        action.sa_sigaction = on_sigxcpu as *const () as libc::sighandler_t;
        action.sa_flags = libc::SA_SIGINFO;
        libc::sigemptyset(&mut action.sa_mask);
        if libc::sigaction(libc::SIGXCPU, &action, std::ptr::null_mut()) != 0 {
            return Err(format!("sigaction(SIGXCPU) failed: {}", std::io::Error::last_os_error()));
        }
        // SIGSEGV and SIGBUS: the default action, so that a fault ends the process. Rust installs a
        // handler for its stack guard. For any other fault that handler resets the signal with
        // rt_sigaction and returns, but the seccomp filter blocks rt_sigaction: the fault would
        // repeat until the CPU limit. A stack overflow now ends by SIGSEGV, not by SIGABRT. Both
        // are deaths of the engine (lost), and the engine is not dumpable, so neither makes a core.
        for sig in [libc::SIGSEGV, libc::SIGBUS] {
            if libc::signal(sig, libc::SIG_DFL) == libc::SIG_ERR {
                return Err(format!("signal({sig}, SIG_DFL) failed: {}", std::io::Error::last_os_error()));
            }
        }
        // Address space: the QuickJS heap limit, plus room for the binary, stack and allocator.
        let address_space = (max_memory as u64).saturating_mul(2).saturating_add(256 * 1024 * 1024);
        if !(set(libc::RLIMIT_CORE, 0)
            && set(libc::RLIMIT_NOFILE, 3)
            && set(libc::RLIMIT_NPROC, 0)
            && set_soft(libc::RLIMIT_CPU, cpu, cpu + 1)
            && set(libc::RLIMIT_AS, address_space))
        {
            return Err(format!("setrlimit failed: {}", std::io::Error::last_os_error()));
        }
        layers.push("rlimits");

        if libc::prctl(libc::PR_SET_DUMPABLE, 0, 0, 0, 0) != 0 {
            return Err(format!("PR_SET_DUMPABLE failed: {}", std::io::Error::last_os_error()));
        }
        layers.push("nodump");
    }

    seccomp().map_err(|e| format!("seccomp filter not applied: {e}"))?;
    layers.push("seccomp");

    Ok(layers.join("+"))
}

/// No kernel layers on other systems (not built or tested here).
#[cfg(not(target_os = "linux"))]
pub fn enter(_timeout_ms: u64, _max_memory: usize) -> Result<String, String> {
    Ok("none".to_string())
}

/// SIGXCPU. From the kernel (si_code SI_KERNEL), it is the CPU rlimit of this run: exit 152
/// (128 + SIGXCPU), which the host reads as the time limit, also through `docker exec`. From
/// another process (kill, si_code SI_USER and others), it is not: exit 70 with a line on stderr,
/// which the host reads as a lost engine. Only async-signal-safe calls (write, _exit).
#[cfg(target_os = "linux")]
extern "C" fn on_sigxcpu(_sig: libc::c_int, info: *mut libc::siginfo_t, _ctx: *mut libc::c_void) {
    const SI_KERNEL: libc::c_int = 0x80;
    unsafe {
        if !info.is_null() && (*info).si_code == SI_KERNEL {
            libc::_exit(152);
        }
        let text = b"codemode-engine: SIGXCPU from another process, not from the CPU limit of this run\n";
        libc::write(2, text.as_ptr().cast(), text.len());
        libc::_exit(70);
    }
}

#[cfg(target_os = "linux")]
fn seccomp() -> Result<(), String> {
    use seccompiler::{
        apply_filter_all_threads, BpfProgram, SeccompAction, SeccompCmpArgLen as Len, SeccompCmpOp as Op, SeccompCondition as Cond,
        SeccompFilter, SeccompRule, TargetArch,
    };
    use std::collections::BTreeMap;

    let arch = if cfg!(target_arch = "x86_64") {
        TargetArch::x86_64
    } else if cfg!(target_arch = "aarch64") {
        TargetArch::aarch64
    } else {
        return Err("unsupported architecture".into());
    };

    fn e<T>(r: Result<T, seccompiler::BackendError>) -> Result<T, String> {
        r.map_err(|e| e.to_string())
    }
    let arg_eq = |idx: u8, v: u64| -> Result<SeccompRule, String> { e(SeccompRule::new(vec![e(Cond::new(idx, Len::Qword, Op::Eq, v))?])) };
    let no_exec = |idx: u8| -> Result<SeccompRule, String> {
        e(SeccompRule::new(vec![e(Cond::new(idx, Len::Dword, Op::MaskedEq(libc::PROT_EXEC as u64), 0))?]))
    };

    let mut rules: BTreeMap<i64, Vec<SeccompRule>> = BTreeMap::new();
    rules.insert(libc::SYS_read, vec![arg_eq(0, 0)?]);
    rules.insert(libc::SYS_write, vec![arg_eq(0, 1)?, arg_eq(0, 2)?]);
    // glibc writes fatal messages (abort, malloc checks) with writev on fd 2.
    rules.insert(libc::SYS_writev, vec![arg_eq(0, 2)?]);
    rules.insert(libc::SYS_mmap, vec![no_exec(2)?]);
    rules.insert(libc::SYS_mprotect, vec![no_exec(2)?]);
    // abort() signals its own thread: tgkill(getpid(), gettid(), SIGABRT). Only this process (thread
    // group) may be the target. Without the condition, code in a broken engine could kill any
    // process of the same user (PHP workers, the engines of other runs). This runs after the fork
    // of --inbox (transport.rs), so the PID is the PID of the engine.
    rules.insert(libc::SYS_tgkill, vec![arg_eq(0, u64::from(std::process::id()))?]);
    for sys in [
        libc::SYS_munmap,
        libc::SYS_mremap,
        libc::SYS_brk,
        libc::SYS_madvise,
        libc::SYS_exit,
        libc::SYS_exit_group,
        libc::SYS_rt_sigreturn,
        libc::SYS_rt_sigprocmask,
        libc::SYS_sigaltstack,
        libc::SYS_futex,
        libc::SYS_getrusage,
        libc::SYS_clock_gettime,
        libc::SYS_getpid,
        libc::SYS_gettid,
        libc::SYS_getrandom,
        libc::SYS_nanosleep,
        libc::SYS_clock_nanosleep,
        libc::SYS_sched_yield,
    ] {
        rules.insert(sys, vec![]);
    }

    let filter = e(SeccompFilter::new(rules, SeccompAction::Errno(libc::EPERM as u32), SeccompAction::Allow, arch))?;
    let program: BpfProgram = filter.try_into().map_err(|e: seccompiler::BackendError| e.to_string())?;
    apply_filter_all_threads(&program).map_err(|e| e.to_string())
}

/// Try what the filter must block, and print the errno of each attempt. Call it only after
/// enter() succeeded: outside the sandbox the attempts really run. `parent` is the PID of the
/// parent process, read before enter(): a process of the same user that the engine must not
/// signal. The test signal is 0, which only checks the permission.
pub fn selftest(layers: &str, parent: u32) {
    use std::io::Write;
    let mut lines = vec![format!("layers: {layers}")];
    #[cfg(target_os = "linux")]
    unsafe {
        let errno = || std::io::Error::last_os_error().to_string();
        let r = libc::open(c"/etc/passwd".as_ptr(), libc::O_RDONLY);
        lines.push(format!("open(/etc/passwd) = {r} {}", if r < 0 { errno() } else { String::new() }));
        let r = libc::socket(libc::AF_INET, libc::SOCK_STREAM, 0);
        lines.push(format!("socket(AF_INET) = {r} {}", if r < 0 { errno() } else { String::new() }));
        let argv = [c"/bin/sh".as_ptr(), std::ptr::null()];
        let r = libc::execve(c"/bin/sh".as_ptr(), argv.as_ptr(), std::ptr::null());
        lines.push(format!("execve(/bin/sh) = {r} {}", if r < 0 { errno() } else { String::new() }));
        let r = libc::syscall(libc::SYS_clone, libc::SIGCHLD as libc::c_long, 0, 0, 0, 0);
        lines.push(format!("clone() = {r} {}", if r < 0 { errno() } else { String::new() }));
        let r = libc::write(3, b"x".as_ptr().cast(), 1);
        lines.push(format!("write(fd 3) = {r} {}", if r < 0 { errno() } else { String::new() }));
        let r = libc::read(1, [0u8; 1].as_mut_ptr().cast(), 1);
        lines.push(format!("read(fd 1) = {r} {}", if r < 0 { errno() } else { String::new() }));
        let p = libc::mmap(std::ptr::null_mut(), 4096, libc::PROT_READ | libc::PROT_EXEC, libc::MAP_PRIVATE | libc::MAP_ANONYMOUS, -1, 0);
        lines.push(format!("mmap(PROT_EXEC) = {} {}", if p == libc::MAP_FAILED { "MAP_FAILED" } else { "ok" }, if p == libc::MAP_FAILED { errno() } else { String::new() }));
        let other = parent as libc::c_long;
        let r = libc::syscall(libc::SYS_tgkill, other, other, 0 as libc::c_long);
        lines.push(format!("tgkill(parent, 0) = {r} {}", if r < 0 { errno() } else { String::new() }));
        let me = libc::getpid() as libc::c_long;
        let r = libc::syscall(libc::SYS_tgkill, me, libc::syscall(libc::SYS_gettid), 0 as libc::c_long);
        lines.push(format!("tgkill(self, 0) = {r} {}", if r < 0 { errno() } else { String::new() }));
        let v = vec![1u8; 32 * 1024 * 1024];
        lines.push(format!("allocate 32 MiB = ok ({})", v.len()));
    }
    let mut out = std::io::stdout().lock();
    for l in lines {
        let _ = writeln!(out, "{l}");
    }
}
