// Compiles src/harness.js and src/intl.js to QuickJS bytecode at build time, so the engine does
// not parse 85 KB of JavaScript in each run (about 3 ms of the start). The engine loads the
// bytecode with JS_ReadObject. The bytecode belongs to the QuickJS-ng of this rquickjs version;
// build.rs and the engine use the same crate, so they agree.
use rquickjs::{qjs, Context, Runtime};
use std::ffi::CString;

fn main() {
    // The Math functions of V8 14.6 (src/v8math.rs): src/base/ieee754.cc with small shims,
    // as C++17 with no C++ library at run time. No FMA contraction, so the doubles are those
    // of node on any x86_64 CPU.
    println!("cargo:rerun-if-changed=vendor/v8-ieee754");
    cc::Build::new()
        .cpp(true)
        .cpp_link_stdlib(None)
        .files(["vendor/v8-ieee754/codemode-ieee754.cc", "vendor/v8-ieee754/src/base/ieee754.cc"])
        .include("vendor/v8-ieee754")
        .flag("-std=c++17")
        .flag_if_supported("-fno-exceptions")
        .flag_if_supported("-fno-rtti")
        .flag_if_supported("-ffp-contract=off")
        .flag_if_supported("-fno-fast-math")
        .warnings(false)
        .compile("v8ieee754");

    // pow of glibc (vendor/arm-pow, src/v8math.rs). On x86_64: a generic build and an FMA build, as
    // glibc has them. -ffp-contract=fast as glibc's GCC default: it changes only the FMA build.
    // On aarch64 glibc has one build, and GCC contracts a*b+c to fmadd there by default: one build
    // with -ffp-contract=fast. Always GCC, also for musl: clang contracts a*b+c in other places,
    // and its FMA build differs from glibc for about 1 input in 4 million (measured on x86_64).
    // CODEMODE_POW_CC sets another compiler, for example a cross compiler. The objects use no C
    // library.
    println!("cargo:rerun-if-changed=vendor/arm-pow");
    println!("cargo:rerun-if-env-changed=CODEMODE_POW_CC");
    let pow_cc = std::env::var("CODEMODE_POW_CC").unwrap_or_else(|_| "gcc".to_string());
    let pow = |name: &str, fma: bool| {
        let mut b = cc::Build::new();
        b.compiler(&pow_cc)
            .file("vendor/arm-pow/codemode-pow.c")
            .include("vendor/arm-pow")
            .define("hidden", "__attribute__((__visibility__(\"hidden\")))")
            .define("CODEMODE_POW_NAME", format!("codemode_pow_{name}").as_str())
            .flag("-ffp-contract=fast")
            .flag_if_supported("-fno-fast-math")
            .warnings(false);
        if fma {
            b.flag("-mfma").flag("-mavx2");
        }
        b.compile(&format!("codemodepow{name}"));
    };
    pow("generic", false);
    if std::env::var("CARGO_CFG_TARGET_ARCH").as_deref() == Ok("x86_64") {
        pow("fma", true);
    }
    cc::Build::new()
        .compiler(&pow_cc)
        .files(["vendor/arm-pow/pow_data.c", "vendor/arm-pow/exp_data.c"])
        .include("vendor/arm-pow")
        .define("hidden", "__attribute__((__visibility__(\"hidden\")))")
        .warnings(false)
        .compile("codemodepowdata");

    let out = std::env::var("OUT_DIR").expect("OUT_DIR");
    let rt = Runtime::new().expect("runtime");
    let ctx = Context::full(&rt).expect("context");
    for (name, file) in [("harness.js", "src/harness.js"), ("intl.js", "src/intl.js")] {
        println!("cargo:rerun-if-changed={file}");
        let source = std::fs::read_to_string(file).expect(file);
        let bytes = ctx.with(|ctx| unsafe {
            let raw = ctx.as_raw().as_ptr();
            let c_source = CString::new(source.as_str()).expect("no NUL in the source");
            let c_name = CString::new(name).expect("name");
            let flags = qjs::JS_EVAL_TYPE_GLOBAL | qjs::JS_EVAL_FLAG_STRICT | qjs::JS_EVAL_FLAG_COMPILE_ONLY | qjs::JS_EVAL_FLAG_BACKTRACE_BARRIER;
            let function = qjs::JS_Eval(raw, c_source.as_ptr(), source.len() as _, c_name.as_ptr(), flags as i32);
            if qjs::JS_IsException(function) {
                let error = rquickjs::Value::from_raw(ctx.clone(), qjs::JS_GetException(raw));
                panic!("{file} does not compile: {error:?}");
            }
            let mut len = 0usize;
            let buffer = qjs::JS_WriteObject(raw, &mut len as *mut usize as *mut _, function, qjs::JS_WRITE_OBJ_BYTECODE as i32);
            qjs::JS_FreeValue(raw, function);
            assert!(!buffer.is_null(), "JS_WriteObject failed for {file}");
            let bytes = std::slice::from_raw_parts(buffer, len).to_vec();
            qjs::js_free(raw, buffer as _);
            bytes
        });
        std::fs::write(format!("{out}/{name}.bc"), bytes).expect("write bytecode");
    }
}
