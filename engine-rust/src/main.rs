//! codemode-engine: runs one code mode program in QuickJS-ng (contract
//! version 1, engine protocol 2; see ../../PROTOCOL.md).
//!
//! The binary contains no file, network, env or process code that
//! JavaScript can reach: rquickjs is built without quickjs-libc and without a
//! module loader. The harness (harness.js) gets a few native functions as
//! arguments of one closure; the program cannot reach them.
//!
//! The engine owns the queue of tool calls: it sends one call at a time and
//! the next one when the result of the last one is in (SPEC 4.6, 8.4).

mod sandbox;
mod transport;
mod v8math;

use std::cell::{Cell, RefCell};
use std::collections::VecDeque;
use std::io::{self, BufRead, BufReader, Read, Write};
use std::rc::Rc;
use std::sync::atomic::{AtomicBool, AtomicU32, AtomicU64, Ordering::Relaxed};
use std::time::{Duration, Instant};

use rquickjs::context::intrinsic;
use rquickjs::{qjs, Context, Ctx, Function, Object, Persistent, Runtime, Value};
use serde::Deserialize;
use serde_json::value::RawValue;

/// The engine protocol of contract version 1 (SPEC 12.4).
const PROTOCOL_VERSION: u32 = 3;
/// Rule 5.5.
const MAX_DEPTH: usize = 500;

/// src/harness.js and src/intl.js as QuickJS bytecode (build.rs).
static HARNESS: &[u8] = include_bytes!(concat!(env!("OUT_DIR"), "/harness.js.bc"));
static INTL: &[u8] = include_bytes!(concat!(env!("OUT_DIR"), "/intl.js.bc"));
const INTL_DATA: &str = include_str!("intl-data.json");
/// A copy of packages/codemode/reference/profile.json. A package test checks
/// that it equals CodeMode\Profile::toArray().
const PROFILE: &str = include_str!("profile.json");

mod alloc_track {
    //! Counts the bytes of the QuickJS heap and enforces the memory limit, so
    //! that the engine knows for sure when a run ran out of memory.
    use rquickjs::allocator::{Allocator, RustAllocator};
    use std::sync::atomic::{AtomicBool, AtomicUsize, Ordering::Relaxed};

    pub static LIMIT: AtomicUsize = AtomicUsize::new(usize::MAX);
    pub static CURRENT: AtomicUsize = AtomicUsize::new(0);
    pub static PEAK: AtomicUsize = AtomicUsize::new(0);
    pub static OOM: AtomicBool = AtomicBool::new(false);

    pub struct Tracking;

    fn reserve(size: usize) -> bool {
        let now = CURRENT.load(Relaxed) + size;
        if now > LIMIT.load(Relaxed) {
            OOM.store(true, Relaxed);
            return false;
        }
        CURRENT.store(now, Relaxed);
        if now > PEAK.load(Relaxed) {
            PEAK.store(now, Relaxed);
        }
        true
    }

    fn release(size: usize) {
        CURRENT.store(CURRENT.load(Relaxed).saturating_sub(size), Relaxed);
    }

    // Count what dealloc will release: the usable size of the block, which
    // can be larger than the request.
    unsafe fn account(p: *mut u8, requested: usize) {
        let usable = RustAllocator::usable_size(p);
        if usable > requested {
            let now = CURRENT.load(Relaxed) + (usable - requested);
            CURRENT.store(now, Relaxed);
            if now > PEAK.load(Relaxed) {
                PEAK.store(now, Relaxed);
            }
        } else if usable < requested {
            release(requested - usable);
        }
    }

    unsafe impl Allocator for Tracking {
        fn alloc(&mut self, size: usize) -> *mut u8 {
            if !reserve(size) {
                return std::ptr::null_mut();
            }
            let p = RustAllocator.alloc(size);
            if p.is_null() {
                release(size);
            } else {
                unsafe { account(p, size) };
            }
            p
        }

        fn calloc(&mut self, count: usize, size: usize) -> *mut u8 {
            let total = count.saturating_mul(size);
            if !reserve(total) {
                return std::ptr::null_mut();
            }
            let p = RustAllocator.calloc(count, size);
            if p.is_null() {
                release(total);
            } else {
                unsafe { account(p, total) };
            }
            p
        }

        unsafe fn dealloc(&mut self, ptr: *mut u8) {
            if !ptr.is_null() {
                release(RustAllocator::usable_size(ptr));
            }
            RustAllocator.dealloc(ptr)
        }

        unsafe fn realloc(&mut self, ptr: *mut u8, new_size: usize) -> *mut u8 {
            let old = if ptr.is_null() { 0 } else { RustAllocator::usable_size(ptr) };
            if new_size > old && !reserve(new_size - old) {
                return std::ptr::null_mut();
            }
            let p = RustAllocator.realloc(ptr, new_size);
            if p.is_null() {
                if new_size > old {
                    release(new_size - old);
                }
                return p;
            }
            let reserved = old.max(new_size);
            let usable = RustAllocator::usable_size(p);
            if usable > reserved {
                let now = CURRENT.load(Relaxed) + (usable - reserved);
                CURRENT.store(now, Relaxed);
                if now > PEAK.load(Relaxed) {
                    PEAK.store(now, Relaxed);
                }
            } else if usable < reserved {
                release(reserved - usable);
            }
            p
        }

        unsafe fn usable_size(ptr: *mut u8) -> usize {
            RustAllocator::usable_size(ptr)
        }
    }
}

// Hooks of the patched QuickJS (vendor/rquickjs-sys/CODEMODE.md).
extern "C" {
    static mut codemode_memory_exceeded: Option<unsafe extern "C" fn()>;
    static mut codemode_math: Option<extern "C" fn(i32, f64, f64) -> f64>;
}

/// QuickJS asks for an ArrayBuffer above 2 GB: past the memory cap of the run (rule 8.6).
unsafe extern "C" fn memory_exceeded() {
    alloc_track::OOM.store(true, Relaxed);
}

fn install_hooks() {
    unsafe {
        codemode_memory_exceeded = Some(memory_exceeded);
        codemode_math = Some(v8math::v8_math);
    }
    v8math::init();
}

#[derive(Deserialize)]
#[serde(rename_all = "camelCase")]
struct Limits {
    timeout_ms: u64,
    max_tool_calls: u32,
    max_output_bytes: usize,
    max_memory_bytes: usize,
    #[serde(default = "default_stack")]
    max_stack_bytes: usize,
    #[serde(default = "default_line")]
    max_line_bytes: usize,
}

fn default_stack() -> usize {
    2 * 1024 * 1024
}

fn default_line() -> usize {
    4 * 1024 * 1024
}

#[derive(Deserialize)]
#[serde(rename_all = "camelCase")]
struct RunMsg {
    t: String,
    #[serde(default)]
    v: u32,
    nonce: String,
    source: String,
    #[serde(default)]
    tools: Vec<String>,
    limits: Limits,
    now_ms: f64,
    seed: u32,
    #[serde(default)]
    input: Option<String>,
}

#[derive(Deserialize)]
struct ResultMsg {
    t: String,
    id: u64,
    ok: bool,
    value: Option<Box<RawValue>>,
    error: Option<String>,
}

/// The end of a run that the program cannot change: a limit, an unsupported
/// construct, a fault of the host or of the engine.
#[derive(Clone, Debug)]
struct Fail {
    kind: &'static str,
    message: String,
    /// Rule 8.4: the calls that are queued and within the cap still go out.
    flush: bool,
}

impl Fail {
    fn new(kind: &'static str, message: impl Into<String>) -> Self {
        Fail { kind, message: message.into(), flush: false }
    }
}

/// The fixed texts of Profile::MESSAGES.
struct Texts {
    time: String,
    tool_calls: String,
    output: String,
    memory: String,
    depth: String,
    module: String,
}

impl Texts {
    fn new(limits: &Limits) -> Texts {
        let profile: serde_json::Value = serde_json::from_str(PROFILE).unwrap_or(serde_json::Value::Null);
        let text = |key: &str, n: Option<String>| {
            let raw = profile["messages"][key].as_str().unwrap_or(key).to_string();
            match n {
                Some(n) => raw.replace("{n}", &n),
                None => raw,
            }
        };
        Texts {
            time: text("limitTime", Some(limits.timeout_ms.to_string())),
            tool_calls: text("limitToolCalls", Some(limits.max_tool_calls.to_string())),
            output: text("limitOutput", Some(limits.max_output_bytes.to_string())),
            memory: text("limitMemory", Some(limits.max_memory_bytes.to_string())),
            depth: text("limitDepth", None),
            module: text("module", None).replace("{what}", "import()"),
        }
    }
}

struct Call {
    id: u64,
    name: String,
    json: String,
}

struct Shared {
    nonce: String,
    max_line: usize,
    max_output: usize,
    max_tool_calls: u32,
    texts: Texts,
    /// Calls the program made (rule 8.4 counts a call when it is made).
    made: Cell<u32>,
    /// Calls sent to the host.
    sent: Cell<u32>,
    output_bytes: Cell<usize>,
    queue: RefCell<VecDeque<Call>>,
    in_flight: Cell<Option<u64>>,
    fatal: RefCell<Option<Fail>>,
}

impl Shared {
    fn set_fatal(&self, fail: Fail) {
        let mut slot = self.fatal.borrow_mut();
        if slot.is_none() {
            *slot = Some(fail);
        }
    }

    /// Write one message line. `body` is the JSON object text without the
    /// braces and without `n`; the run token is added here.
    fn send(&self, body: &str) -> Result<(), Fail> {
        let token = quote(&self.nonce);
        let len = body.len() + token.len() + 8;
        if len > self.max_line {
            return Err(Fail::new("limit", line_message(self.max_line)));
        }
        let mut line = String::with_capacity(len + 1);
        line.push_str("{\"n\":");
        line.push_str(&token);
        line.push(',');
        line.push_str(body);
        line.push_str("}\n");
        write_line(line.as_bytes(), false)
    }

    fn send_call(&self, call: &Call) -> Result<(), Fail> {
        let mut body = String::with_capacity(call.json.len() + call.name.len() + 48);
        body.push_str("\"t\":\"call\",\"id\":");
        body.push_str(&call.id.to_string());
        body.push_str(",\"name\":");
        body.push_str(&quote(&call.name));
        body.push_str(",\"arguments\":");
        body.push_str(&call.json);
        self.send(&body)?;
        self.sent.set(self.sent.get() + 1);
        SENT.store(self.sent.get(), Relaxed);
        self.in_flight.set(Some(call.id));
        Ok(())
    }
}

fn line_message(max: usize) -> String {
    format!("Message limit exceeded: one message between the engine and the host can be at most {max} bytes.")
}

/// Serializes writes to stdout between the main thread and the watchdog.
static STDOUT: std::sync::Mutex<bool> = std::sync::Mutex::new(false);
/// Calls sent, for the watchdog's done message.
static SENT: AtomicU32 = AtomicU32::new(0);
/// Nanoseconds after BASE at which the watchdog fires; 0 while no program runs.
static FIRE_AT: AtomicU64 = AtomicU64::new(0);
/// A program asked for a module (import()).
static MODULE_USED: AtomicBool = AtomicBool::new(false);

/// Write one line under the stdout lock. With `last`, mark the run finished:
/// after that no other line goes out (the watchdog stays quiet).
fn write_line(line: &[u8], last: bool) -> Result<(), Fail> {
    let mut finished = STDOUT.lock().unwrap_or_else(|e| e.into_inner());
    if *finished {
        return Err(Fail::new("runtime", "the run already ended"));
    }
    if last {
        *finished = true;
    }
    let mut out = io::stdout().lock();
    out.write_all(line)
        .and_then(|_| out.flush())
        .map_err(|e| Fail::new("runtime", format!("The host closed the pipe: {e}")))
}

/// The deadline inside the engine, also for native code that never polls the
/// interrupt handler (for example Array.prototype.join of 2^32 - 1 holes): a
/// thread that wakes up shortly after the deadline, writes the done message
/// and ends the process. It starts before the sandbox (seccomp TSYNC covers
/// it) and waits until the program starts. It touches no JavaScript state.
fn start_watchdog(nonce: &str, message: &str, base: Instant) {
    let token = quote(nonce);
    let message = quote(message);
    // The thread must finish its start (glibc registers rseq, Rust sets up the
    // signal stack) before the seccomp filter, or glibc aborts the process.
    let (up, wait_up) = std::sync::mpsc::sync_channel::<()>(1);
    let spawned = std::thread::Builder::new().stack_size(64 * 1024).spawn(move || {
        let _ = up.send(());
        loop {
            let fire = FIRE_AT.load(Relaxed);
            let now = base.elapsed().as_nanos() as u64;
            if fire != 0 && now >= fire {
                break;
            }
            let wait = if fire == 0 { 5_000_000 } else { (fire - now).min(50_000_000) };
            std::thread::sleep(Duration::from_nanos(wait));
        }
        let line = format!(
            "{{\"n\":{token},\"t\":\"done\",\"ok\":false,\"json\":null,\"noValue\":false,\"error\":{{\"type\":\"limit\",\"message\":{message},\"line\":null,\"column\":null}},\"toolCalls\":{},\"stats\":{{\"watchdog\":1}}}}\n",
            SENT.load(Relaxed)
        );
        if write_line(line.as_bytes(), true).is_ok() {
            unsafe { libc::_exit(0) };
        }
    });
    if spawned.is_ok() {
        let _ = wait_up.recv();
    }
}

/// A JSON string literal of `s`.
fn quote(s: &str) -> String {
    serde_json::to_string(s).unwrap_or_else(|_| "\"\"".to_string())
}

/// The deepest nesting of [ and { in a JSON text (rule 5.5).
fn depth_of(json: &[u8]) -> usize {
    let mut depth = 0usize;
    let mut max = 0usize;
    let mut in_string = false;
    let mut i = 0;
    while i < json.len() {
        let c = json[i];
        if in_string {
            if c == b'\\' {
                i += 1;
            } else if c == b'"' {
                in_string = false;
            }
        } else if c == b'"' {
            in_string = true;
        } else if c == b'[' || c == b'{' {
            depth += 1;
            if depth > max {
                max = depth;
            }
        } else if c == b']' || c == b'}' {
            depth = depth.saturating_sub(1);
        }
        i += 1;
    }
    max
}

/// Rule 5.6: JSON.stringify writes a lone surrogate as an escape \udXXX. It
/// becomes U+FFFD. A pair is never escaped, so every such escape is lone.
fn fix_surrogates(json: &str) -> String {
    if !json.contains("\\ud") && !json.contains("\\uD") {
        return json.to_string();
    }
    let b = json.as_bytes();
    let mut out = String::with_capacity(json.len());
    let mut i = 0;
    let mut start = 0;
    while i < b.len() {
        if b[i] == b'\\' {
            if i + 5 < b.len()
                && b[i + 1] == b'u'
                && (b[i + 2] == b'd' || b[i + 2] == b'D')
                && matches!(b[i + 3], b'8'..=b'9' | b'a'..=b'f' | b'A'..=b'F')
                && b[i + 4].is_ascii_hexdigit()
                && b[i + 5].is_ascii_hexdigit()
            {
                out.push_str(&json[start..i]);
                out.push('\u{FFFD}');
                i += 6;
                start = i;
                continue;
            }
            i += 2;
            continue;
        }
        i += 1;
    }
    out.push_str(&json[start..]);
    out
}

/// Rule 7.8: at most 4096 bytes, cut on a UTF-8 character boundary.
fn cut(text: &str) -> &str {
    if text.len() <= 4096 {
        return text;
    }
    let mut end = 4096;
    while !text.is_char_boundary(end) {
        end -= 1;
    }
    &text[..end]
}

fn read_line_capped<R: BufRead>(reader: &mut R, cap: usize) -> Result<Option<Vec<u8>>, String> {
    let mut buf = Vec::new();
    let n = reader.take(cap as u64 + 1).read_until(b'\n', &mut buf).map_err(|e| e.to_string())?;
    if n == 0 {
        return Ok(None);
    }
    if buf.last() == Some(&b'\n') {
        buf.pop();
    } else if buf.len() > cap {
        return Err(line_message(cap));
    }
    Ok(Some(buf))
}

fn main() {
    // No core dump from here on: not while the engine reads the run message, and not in the
    // relay of --inbox (sandbox::no_core). It fails closed, as the other layers do.
    if let Err(e) = sandbox::no_core() {
        fatal_startup(&format!("core dumps not disabled, refusing to run: {e}"));
    }
    // UTC for every local-time function, without a file (rule 9.4).
    std::env::set_var("TZ", "UTC");
    install_hooks();
    let args: Vec<String> = std::env::args().collect();
    if args.iter().any(|a| a == "--version") {
        println!("codemode-engine {} protocol {} quickjs-ng 0.18.0", env!("CARGO_PKG_VERSION"), PROTOCOL_VERSION);
        return;
    }
    let sandbox_off = args.iter().any(|a| a == "--no-sandbox");
    if args.iter().any(|a| a == "--sandbox-selftest") {
        // Without the sandbox the attempts would really run (an execve of /bin/sh, for one), so
        // the self-test tries them only inside it. qemu-user, for example, has no seccomp.
        // getppid is not allowed in the filter, so read the parent before enter().
        let parent = std::os::unix::process::parent_id();
        match sandbox::enter(1000, 64 * 1024 * 1024) {
            Ok(layers) => {
                sandbox::selftest(&layers, parent);
                std::process::exit(0);
            }
            Err(e) => {
                println!("layers: NOT APPLIED: {e}");
                std::process::exit(1);
            }
        }
    }

    // --input <file> or --inbox <prefix>: input from files, for sandboxes
    // whose exec has no stdin (transport.rs). Without a flag: stdin.
    if let Err(e) = transport::apply(&args) {
        fatal_startup(&format!("input transport: {e}"));
    }

    let stdin = io::stdin();
    let mut reader = BufReader::with_capacity(64 * 1024, stdin.lock());
    // The first line is the run message. 64 MiB is a hard ceiling before we know the limits.
    let first = match read_line_capped(&mut reader, 64 * 1024 * 1024) {
        Ok(Some(line)) => line,
        Ok(None) => fatal_startup("no run message on stdin"),
        Err(e) => fatal_startup(&e),
    };
    // The version comes first, so that an old or new host gets a clear answer.
    let version = serde_json::from_slice::<serde_json::Value>(&first).ok().and_then(|v| v.get("v").and_then(|v| v.as_u64()));
    if version != Some(PROTOCOL_VERSION as u64) {
        fatal_startup(&format!(
            "protocol mismatch: this engine speaks protocol {PROTOCOL_VERSION}, the host sent protocol {}",
            version.map_or("none".to_string(), |v| v.to_string())
        ));
    }
    let run: RunMsg = match serde_json::from_slice(&first) {
        Ok(r) => r,
        Err(e) => fatal_startup(&format!("bad run message: {e}")),
    };
    if run.t != "run" || run.v != PROTOCOL_VERSION {
        fatal_startup("the first message must be a run message");
    }

    let texts = Texts::new(&run.limits);
    let base = Instant::now();
    start_watchdog(&run.nonce, &texts.time, base);

    // Defense in depth, before any program runs: close fds, rlimits, then a
    // seccomp filter that allows only read(0), write(1|2), memory and exit.
    // It fails closed: without every layer the engine does not run a program.
    let sandbox_report = if sandbox_off {
        "off".to_string()
    } else {
        match sandbox::enter(run.limits.timeout_ms, run.limits.max_memory_bytes) {
            Ok(report) => report,
            Err(e) => fatal_startup(&format!("sandbox not applied, refusing to run: {e}")),
        }
    };

    let shared = Rc::new(Shared {
        nonce: run.nonce.clone(),
        max_line: run.limits.max_line_bytes,
        max_output: run.limits.max_output_bytes,
        max_tool_calls: run.limits.max_tool_calls,
        texts,
        made: Cell::new(0),
        sent: Cell::new(0),
        output_bytes: Cell::new(0),
        queue: RefCell::new(VecDeque::new()),
        in_flight: Cell::new(None),
        fatal: RefCell::new(None),
    });

    let mut started_at = None;
    let outcome = execute(&run, shared, &mut reader, &sandbox_report, base, &mut started_at);
    let (shared, outcome) = outcome;
    let engine_ms = started_at.map_or(0.0, |s: Instant| s.elapsed().as_secs_f64() * 1000.0);
    let stats = format!(
        "{{\"engineMs\":{engine_ms},\"memoryPeakBytes\":{},\"peakRssKb\":{}}}",
        alloc_track::PEAK.load(Relaxed),
        peak_rss_kb(),
    );
    let body = match outcome {
        End::Value { json, no_value } => format!(
            "\"t\":\"done\",\"ok\":true,\"json\":{},\"noValue\":{no_value},\"error\":null,\"toolCalls\":{},\"stats\":{stats}",
            quote(&json),
            shared.sent.get()
        ),
        End::Error { kind, message, line, column, stdin_closed } => format!(
            "\"t\":\"done\",\"ok\":false,\"json\":null,\"noValue\":false,\"error\":{{\"type\":{},\"message\":{},\"line\":{},\"column\":{}}},\"toolCalls\":{},\"stdinClosed\":{stdin_closed},\"stats\":{stats}",
            quote(kind),
            quote(cut(&message)),
            line.map_or("null".to_string(), |v| v.to_string()),
            column.map_or("null".to_string(), |v| v.to_string()),
            shared.sent.get()
        ),
    };
    let line = format!("{{\"n\":{},{body}}}\n", quote(&shared.nonce));
    if write_line(line.as_bytes(), true).is_err() {
        std::process::exit(3);
    }
    // Skip destructors: the process ends here and QuickJS teardown costs time.
    std::process::exit(0);
}

fn fatal_startup(message: &str) -> ! {
    let _ = writeln!(io::stderr(), "codemode-engine: {message}");
    std::process::exit(2);
}

fn peak_rss_kb() -> i64 {
    let mut usage: libc::rusage = unsafe { std::mem::zeroed() };
    if unsafe { libc::getrusage(libc::RUSAGE_SELF, &mut usage) } == 0 {
        usage.ru_maxrss
    } else {
        -1
    }
}

type Intrinsics = (
    intrinsic::Date,
    intrinsic::Eval,
    intrinsic::RegExpCompiler,
    intrinsic::RegExp,
    intrinsic::Json,
    intrinsic::Proxy,
    intrinsic::MapSet,
    intrinsic::TypedArrays,
    intrinsic::Promise,
    intrinsic::WeakRef,
);

/// How a run ended.
enum End {
    Value { json: String, no_value: bool },
    Error { kind: &'static str, message: String, line: Option<u32>, column: Option<u32>, stdin_closed: bool },
}

impl From<Fail> for End {
    fn from(f: Fail) -> End {
        End::Error { kind: f.kind, message: f.message, line: None, column: None, stdin_closed: false }
    }
}

unsafe extern "C" fn module_loader(ctx: *mut qjs::JSContext, _name: *const std::ffi::c_char, _opaque: *mut std::ffi::c_void) -> *mut qjs::JSModuleDef {
    MODULE_USED.store(true, Relaxed);
    qjs::JS_ThrowTypeError(ctx, c"%s".as_ptr(), c"Modules are not available in this runtime.".as_ptr());
    std::ptr::null_mut()
}

fn execute<R: BufRead>(
    run: &RunMsg,
    shared: Rc<Shared>,
    reader: &mut R,
    sandbox_report: &str,
    base: Instant,
    started_at: &mut Option<Instant>,
) -> (Rc<Shared>, End) {
    let rt = match Runtime::new_with_alloc(alloc_track::Tracking) {
        Ok(rt) => rt,
        Err(e) => return (shared, Fail::new("runtime", format!("engine start failed: {e}")).into()),
    };
    alloc_track::LIMIT.store(run.limits.max_memory_bytes, Relaxed);
    rt.set_max_stack_size(run.limits.max_stack_bytes);
    // Filled when the harness exists; the rejection tracker reports to it.
    let tracker: Rc<RefCell<Option<Persistent<Function<'static>>>>> = Rc::new(RefCell::new(None));
    {
        let slot = tracker.clone();
        rt.set_host_promise_rejection_tracker(Some(Box::new(move |ctx: Ctx<'_>, promise: Value<'_>, reason: Value<'_>, handled: bool| {
            let f = slot.borrow().clone();
            if let Some(f) = f {
                if let Ok(f) = f.restore(&ctx) {
                    let _ = f.call::<_, ()>((promise, reason, handled));
                }
            }
        })));
    }
    let deadline = Rc::new(Cell::new(None::<Instant>));
    let timed_out = Rc::new(Cell::new(false));
    {
        let sh = shared.clone();
        let deadline = deadline.clone();
        let timed_out = timed_out.clone();
        rt.set_interrupt_handler(Some(Box::new(move || {
            if sh.fatal.borrow().is_some() || alloc_track::OOM.load(Relaxed) || MODULE_USED.load(Relaxed) {
                return true;
            }
            if let Some(d) = deadline.get() {
                if Instant::now() >= d {
                    timed_out.set(true);
                    return true;
                }
            }
            false
        })));
    }
    let ctx = match Context::custom::<Intrinsics>(&rt) {
        Ok(c) => c,
        Err(e) => return (shared, Fail::new("runtime", format!("engine start failed: {e}")).into()),
    };
    let end = ctx.with(|ctx| {
        unsafe {
            let raw_rt = qjs::JS_GetRuntime(ctx.as_raw().as_ptr());
            qjs::JS_SetModuleLoaderFunc(raw_rt, None, Some(module_loader), std::ptr::null_mut());
        }
        let mut env = Env { shared: &shared, deadline: &deadline, timed_out: &timed_out };
        run_in_context(&ctx, run, &mut env, reader, sandbox_report, base, started_at, &tracker)
    });
    (shared, end)
}

struct Env<'a> {
    shared: &'a Rc<Shared>,
    deadline: &'a Rc<Cell<Option<Instant>>>,
    timed_out: &'a Rc<Cell<bool>>,
}

impl Env<'_> {
    /// The first thing that stopped the run, if any.
    fn stopped(&self) -> Option<Fail> {
        stopped(self.shared, self.deadline.get(), self.timed_out.get())
    }
}

fn stopped(shared: &Shared, deadline: Option<Instant>, timed_out: bool) -> Option<Fail> {
    if let Some(f) = shared.fatal.borrow().clone() {
        return Some(f);
    }
    if alloc_track::OOM.load(Relaxed) {
        return Some(Fail::new("limit", shared.texts.memory.clone()));
    }
    if MODULE_USED.load(Relaxed) {
        return Some(Fail::new("unsupported", shared.texts.module.clone()));
    }
    if timed_out || deadline.is_some_and(|d| Instant::now() >= d) {
        return Some(Fail::new("limit", shared.texts.time.clone()));
    }
    None
}

#[allow(clippy::too_many_arguments)]
fn run_in_context<'js, R: BufRead>(
    ctx: &Ctx<'js>,
    run: &RunMsg,
    env: &mut Env<'_>,
    reader: &mut R,
    sandbox_report: &str,
    base: Instant,
    started_at: &mut Option<Instant>,
    tracker: &Rc<RefCell<Option<Persistent<Function<'static>>>>>,
) -> End {
    let shared = env.shared.clone();
    let harness_fail = |what: &str, e: rquickjs::Error| -> End {
        let text = if let rquickjs::Error::Exception = e {
            let v = ctx.catch();
            v.as_object().and_then(|o| o.get::<_, String>("message").ok()).unwrap_or_else(|| "exception".to_string())
        } else {
            e.to_string()
        };
        Fail::new("runtime", format!("engine fault in {what}: {text}")).into()
    };

    // ---- native functions of the harness ----
    let natives = match Object::new(ctx.clone()) {
        Ok(o) => o,
        Err(e) => return harness_fail("natives", e),
    };
    let sh = shared.clone();
    let call = Function::new(ctx.clone(), move |name: rquickjs::String<'js>, json: rquickjs::String<'js>| -> rquickjs::Result<f64> {
        if sh.fatal.borrow().is_some() {
            return Ok(-1.0);
        }
        let count = sh.made.get() + 1;
        if count > sh.max_tool_calls {
            let mut f = Fail::new("limit", sh.texts.tool_calls.clone());
            f.flush = true;
            sh.set_fatal(f);
            return Ok(-1.0);
        }
        let json = json.to_string()?;
        if json.len() + 64 > sh.max_line {
            sh.set_fatal(Fail::new("limit", line_message(sh.max_line)));
            return Ok(-1.0);
        }
        sh.made.set(count);
        let id = count as u64;
        sh.queue.borrow_mut().push_back(Call { id, name: name.to_string()?, json: fix_surrogates(&json) });
        Ok(id as f64)
    });
    let sh = shared.clone();
    let log = Function::new(ctx.clone(), move |line: rquickjs::String<'js>| -> rquickjs::Result<()> {
        if sh.fatal.borrow().is_some() {
            return Ok(());
        }
        let line = line.to_string()?;
        let total = sh.output_bytes.get() + line.len() + 1;
        if total > sh.max_output {
            sh.set_fatal(Fail::new("limit", sh.texts.output.clone()));
            return Ok(());
        }
        sh.output_bytes.set(total);
        if let Err(f) = sh.send(&format!("\"t\":\"log\",\"line\":{}", quote(&line))) {
            sh.set_fatal(f);
        }
        Ok(())
    });
    let sh = shared.clone();
    let end_fn = Function::new(ctx.clone(), move |kind: String, message: String| {
        let kind: &'static str = match kind.as_str() {
            "unsupported" => "unsupported",
            "limit" => "limit",
            "syntax" => "syntax",
            _ => "runtime",
        };
        sh.set_fatal(Fail::new(kind, message));
    });
    let depth = Function::new(ctx.clone(), |json: rquickjs::String<'js>| -> rquickjs::Result<f64> {
        Ok(depth_of(json.to_string()?.as_bytes()) as f64)
    });
    let fix_json = Function::new(ctx.clone(), |json: rquickjs::String<'js>| -> rquickjs::Result<String> { Ok(fix_surrogates(&json.to_string()?)) });
    let is_error = Function::new(ctx.clone(), |v: Value<'js>| v.is_error());
    let is_promise = Function::new(ctx.clone(), |v: Value<'js>| v.is_promise());
    let is_proxy = Function::new(ctx.clone(), |v: Value<'js>| unsafe { qjs::JS_IsProxy(v.as_raw()) });
    let compiles = Function::new(ctx.clone(), |ctx: Ctx<'js>, text: String| -> bool { compiles(&ctx, &text) });
    let load_intl = Function::new(ctx.clone(), |ctx: Ctx<'js>| -> rquickjs::Result<Value<'js>> { eval_bytecode(&ctx, INTL) });
    let intl_data = Function::new(ctx.clone(), || INTL_DATA);
    for (name, f) in [
        ("call", call),
        ("log", log),
        ("end", end_fn),
        ("depth", depth),
        ("fixJson", fix_json),
        ("isError", is_error),
        ("isPromise", is_promise),
        ("isProxy", is_proxy),
        ("compiles", compiles),
        ("loadIntl", load_intl),
        ("intlData", intl_data),
    ] {
        match f {
            Ok(f) => {
                if let Err(e) = natives.set(name, f) {
                    return harness_fail("natives", e);
                }
            }
            Err(e) => return harness_fail("natives", e),
        }
    }

    // ---- the harness ----
    let harness_fn: Function = match eval_bytecode(&ctx, HARNESS).and_then(|v| v.into_function().ok_or(rquickjs::Error::Exception)) {
        Ok(f) => f,
        Err(e) => return harness_fail("harness", e),
    };
    let cfg = match Object::new(ctx.clone()) {
        Ok(o) => o,
        Err(e) => return harness_fail("harness", e),
    };
    let profile = match ctx.json_parse(PROFILE) {
        Ok(p) => p,
        Err(e) => return harness_fail("profile", e),
    };
    let names = match rquickjs::Array::new(ctx.clone()) {
        Ok(a) => a,
        Err(e) => return harness_fail("harness", e),
    };
    for (i, name) in run.tools.iter().enumerate() {
        if let Err(e) = names.set(i, name.as_str()) {
            return harness_fail("harness", e);
        }
    }
    let set = |k: &str, v: Value<'js>| cfg.set(k, v);
    let r = set("names", names.into_value())
        .and_then(|_| set("profile", profile))
        .and_then(|_| cfg.set("nowMs", run.now_ms))
        .and_then(|_| cfg.set("seed", run.seed as f64))
        .and_then(|_| cfg.set("inputJson", run.input.as_deref().unwrap_or("null")))
        .and_then(|_| cfg.set("source", run.source.as_str()))
        .and_then(|_| cfg.set("maxDepth", MAX_DEPTH as f64));
    if let Err(e) = r {
        return harness_fail("harness", e);
    }
    let harness: Object = match harness_fn.call((natives, cfg)) {
        Ok(h) => h,
        Err(e) => return harness_fail("harness", e),
    };
    let get = |k: &str| harness.get::<_, Function>(k);
    let (prepare, compile_error, start, settle, finish, track) =
        match (get("prepare"), get("compileError"), get("start"), get("settle"), get("finish"), get("track")) {
            (Ok(a), Ok(b), Ok(c), Ok(d), Ok(e), Ok(f)) => (a, b, c, d, e, f),
            _ => return Fail::new("runtime", "engine fault: the harness is incomplete").into(),
        };
    *tracker.borrow_mut() = Some(Persistent::save(ctx, track));

    // The sandbox is in place and the program starts now (rule 8.2).
    let now = Instant::now();
    *started_at = Some(now);
    let program_deadline = now + Duration::from_millis(run.limits.timeout_ms);
    env.deadline.set(Some(program_deadline));
    FIRE_AT.store((program_deadline - base).as_nanos() as u64 + 40_000_000, Relaxed);
    if let Err(f) = shared.send(&format!("\"t\":\"ready\",\"protocol\":{PROTOCOL_VERSION},\"sandbox\":{}", quote(sandbox_report))) {
        return f.into();
    }

    // Source form 1 or 2 (rules 3.3 to 3.5). Nothing of the program runs here, but the work counts
    // against the limits of the run: a source too large for the memory limit ends it with limit.
    let prepared: Object = match prepare.call((run.source.as_str(),)) {
        Ok(p) => p,
        Err(e) => {
            if let Some(f) = env.stopped() {
                return f.into();
            }
            return harness_fail("prepare", e);
        }
    };
    let text: String = prepared.get("text").unwrap_or_default();
    let form: f64 = prepared.get("form").unwrap_or(1.0);

    // A syntax error or a module that the harness found on tokens: the program fails at its start.
    if let Ok(Some(error)) = prepared.get::<_, Option<Object>>("error") {
        return end_from(&error);
    }
    let program: Value = match ctx.eval_with_options::<Value, _>(text, script_options("program.js")) {
        Ok(v) => v,
        Err(rquickjs::Error::Exception) => {
            let err = ctx.catch();
            if let Some(f) = env.stopped() {
                return f.into();
            }
            // Rule 3.8 before syntax.
            return match compile_error.call::<_, Object>((err,)) {
                Ok(o) => end_from(&o),
                Err(e) => harness_fail("compileError", e),
            };
        }
        Err(e) => return harness_fail("compile", e),
    };

    if let Err(e) = start.call::<_, ()>((program, form)) {
        return env.stopped().map(End::from).unwrap_or_else(|| harness_fail("start", e));
    }

    // ---- the run loop (rules 6.1, 6.2, 8.3, 8.4) ----
    let mut stdin_closed = false;
    loop {
        if let Err(job_err) = ctx.drain_jobs() {
            // A job fails only for an uncatchable error: a limit or a fault.
            if env.stopped().is_none() {
                let value = job_err.into_value(ctx).unwrap_or_else(|_| Value::new_undefined(ctx.clone()));
                let text = value.as_object().and_then(|o| o.get::<_, String>("message").ok()).unwrap_or_default();
                shared.set_fatal(Fail::new("runtime", format!("engine fault in a job: {text}")));
            }
        }
        if let Some(f) = env.stopped() {
            // A limit sends the queued calls first (rule 4.7). Input that ends during it is
            // reported, so that the replay bridge runs those calls in its next round.
            let closed = f.flush && flush_queue(&shared, reader);
            let mut end: End = f.into();
            if let End::Error { stdin_closed: s, .. } = &mut end {
                *s = closed;
            }
            return end;
        }
        if shared.in_flight.get().is_none() {
            let next = shared.queue.borrow_mut().pop_front();
            match next {
                Some(call) => {
                    if let Err(f) = shared.send_call(&call) {
                        shared.set_fatal(f);
                        continue;
                    }
                }
                None => break,
            }
        }
        // Wait for the result of the call in flight. The watchdog ends the
        // process at the deadline if the host takes too long.
        let line = match read_line_capped(reader, shared.max_line) {
            Ok(Some(line)) => line,
            Ok(None) => {
                stdin_closed = true;
                shared.set_fatal(Fail::new("runtime", "The host closed stdin before it answered a tool call."));
                break;
            }
            Err(e) => {
                shared.set_fatal(Fail::new("limit", e));
                continue;
            }
        };
        let msg: ResultMsg = match serde_json::from_slice(&line) {
            Ok(m) => m,
            Err(e) => {
                shared.set_fatal(Fail::new("runtime", format!("engine fault: the host sent a result that is not valid: {e}")));
                continue;
            }
        };
        if msg.t != "result" || Some(msg.id) != shared.in_flight.get() {
            shared.set_fatal(Fail::new("runtime", "engine fault: the host answered a call that is not in flight"));
            continue;
        }
        shared.in_flight.set(None);
        // Rule 8.3: a result after the deadline ends the run.
        if let Some(f) = env.stopped() {
            shared.set_fatal(f);
            continue;
        }
        // The next queued call goes out before the program sees this result.
        let next = shared.queue.borrow_mut().pop_front();
        if let Some(call) = next {
            if let Err(f) = shared.send_call(&call) {
                shared.set_fatal(f);
                continue;
            }
        }
        let payload: Value = if msg.ok {
            let raw = msg.value.as_ref().map(|v| v.get()).unwrap_or("null");
            if depth_of(raw.as_bytes()) > MAX_DEPTH {
                shared.set_fatal(Fail::new("limit", shared.texts.depth.clone()));
                continue;
            }
            match ctx.json_parse(raw) {
                Ok(v) => v,
                Err(_) => {
                    let _ = ctx.catch();
                    shared.set_fatal(env.stopped().unwrap_or_else(|| Fail::new("runtime", "engine fault: the host sent a result that is not JSON")));
                    continue;
                }
            }
        } else {
            match rquickjs::String::from_str(ctx.clone(), msg.error.as_deref().unwrap_or("Tool call failed.")) {
                Ok(s) => s.into_value(),
                Err(_) => {
                    shared.set_fatal(env.stopped().unwrap_or_else(|| Fail::new("runtime", "engine fault: cannot hold the tool error")));
                    continue;
                }
            }
        };
        if let Err(e) = settle.call::<_, ()>((msg.id as f64, msg.ok, payload)) {
            if env.stopped().is_none() {
                let _ = harness_fail("settle", e);
                shared.set_fatal(Fail::new("runtime", "engine fault in settle"));
            }
        }
    }
    if let Some(f) = env.stopped() {
        let mut end: End = f.into();
        if let End::Error { stdin_closed: s, .. } = &mut end {
            *s = stdin_closed;
        }
        return end;
    }

    // ---- the end of the run (rules 6.3 to 6.7) ----
    let outcome: Object = match finish.call::<_, Object>(()) {
        Ok(o) => o,
        Err(e) => {
            return env.stopped().map(End::from).unwrap_or_else(|| harness_fail("finish", e));
        }
    };
    if let Some(f) = env.stopped() {
        return f.into();
    }
    match end_from(&outcome) {
        End::Value { json, no_value } => {
            if depth_of(json.as_bytes()) > MAX_DEPTH {
                return Fail::new("limit", shared.texts.depth.clone()).into();
            }
            let json = fix_surrogates(&json);
            if shared.output_bytes.get() + json.len() > shared.max_output {
                return Fail::new("limit", shared.texts.output.clone()).into();
            }
            End::Value { json, no_value }
        }
        other => other,
    }
}

/// Rule 8.4: after the call over the cap, the calls that are queued and
/// within the cap still go to the host, one at a time. Their results are
/// not given to the program.
/// Send the queued calls, one at a time. Returns true when stdin ended while a call waited.
fn flush_queue<R: BufRead>(shared: &Shared, reader: &mut R) -> bool {
    loop {
        if shared.in_flight.get().is_some() {
            match read_line_capped(reader, shared.max_line) {
                Ok(Some(_)) => shared.in_flight.set(None),
                Ok(None) => return true,
                Err(_) => return false,
            }
        }
        let next = shared.queue.borrow_mut().pop_front();
        match next {
            Some(call) => {
                if shared.send_call(&call).is_err() {
                    return false;
                }
            }
            None => return false,
        }
    }
}

/// The outcome object of harness.finish(): { ok, json, noValue } or
/// { ok: false, type, message, line, column }.
fn end_from(o: &Object<'_>) -> End {
    let ok: bool = o.get("ok").unwrap_or(false);
    if ok {
        return End::Value { json: o.get("json").unwrap_or_else(|_| "null".to_string()), no_value: o.get("noValue").unwrap_or(false) };
    }
    let kind: String = o.get("type").unwrap_or_else(|_| "runtime".to_string());
    let kind: &'static str = match kind.as_str() {
        "syntax" => "syntax",
        "unsupported" => "unsupported",
        "tool" => "tool",
        "limit" => "limit",
        _ => "runtime",
    };
    let pos = |k: &str| o.get::<_, Option<f64>>(k).ok().flatten().filter(|n| *n >= 1.0).map(|n| n as u32);
    End::Error {
        kind,
        message: o.get("message").unwrap_or_default(),
        line: pos("line"),
        column: pos("column"),
        stdin_closed: false,
    }
}

fn script_options(name: &str) -> rquickjs::context::EvalOptions {
    let mut opts = rquickjs::context::EvalOptions::default();
    opts.global = true;
    opts.strict = true;
    opts.backtrace_barrier = true;
    opts.promise = false;
    opts.filename = Some(name.to_string());
    opts
}

/// Run a script that build.rs compiled to bytecode, and return its value.
fn eval_bytecode<'js>(ctx: &Ctx<'js>, bytecode: &[u8]) -> rquickjs::Result<Value<'js>> {
    let raw = ctx.as_raw().as_ptr();
    unsafe {
        let function = qjs::JS_ReadObject(raw, bytecode.as_ptr(), bytecode.len() as _, qjs::JS_READ_OBJ_BYTECODE as i32);
        if qjs::JS_IsException(function) {
            return Err(rquickjs::Error::Exception);
        }
        // JS_EvalFunction frees the function.
        let value = qjs::JS_EvalFunction(raw, function);
        if qjs::JS_IsException(value) {
            return Err(rquickjs::Error::Exception);
        }
        Ok(Value::from_raw(ctx.clone(), value))
    }
}

/// True when the text compiles as a strict script. Nothing runs.
fn compiles(ctx: &Ctx<'_>, source: &str) -> bool {
    let Ok(c_source) = std::ffi::CString::new(source) else { return false };
    let raw = ctx.as_raw().as_ptr();
    unsafe {
        let v = qjs::JS_Eval(
            raw,
            c_source.as_ptr(),
            source.len() as _,
            c"program.js".as_ptr(),
            (qjs::JS_EVAL_TYPE_GLOBAL | qjs::JS_EVAL_FLAG_STRICT | qjs::JS_EVAL_FLAG_COMPILE_ONLY) as i32,
        );
        if qjs::JS_IsException(v) {
            let e = qjs::JS_GetException(raw);
            qjs::JS_FreeValue(raw, e);
            false
        } else {
            qjs::JS_FreeValue(raw, v);
            true
        }
    }
}
