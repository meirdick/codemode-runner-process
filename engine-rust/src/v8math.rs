//! The Math functions of V8 (rule 13.11). QuickJS calls the C library of the
//! host, and glibc and musl give other doubles than node for some inputs.
//!
//! The patched QuickJS (vendor/rquickjs-sys/CODEMODE.md) calls the hook
//! `codemode_math`, which main.rs sets to `v8_math`, for each Math function
//! and for the `**` operator. `v8_math` runs the code that node 26 runs:
//!
//! - vendor/v8-ieee754: `src/base/ieee754.cc` of V8 14.6 (fdlibm, BSD
//!   licenses), built by build.rs without `V8_USE_LIBM_TRIG_FUNCTIONS`, as
//!   node builds it. So sin and cos are fdlibm too.
//! - pow: V8 `math::pow` (`src/numbers/ieee754.cc`, flag `use_std_math_pow`,
//!   true on Linux) calls `std::pow` of the C library with a few special
//!   cases. node on Linux links glibc, and glibc on x86_64 picks a generic or
//!   an FMA build of the ARM pow by the CPU. vendor/arm-pow has both builds;
//!   `pow` picks as glibc does, on the glibc and on the musl engine.
//!
//! Math.hypot and Number.prototype.toString(radix) are in the quickjs.c patch.
//! The package test "gives the V8 double for each Math function" (EngineTest)
//! compares the engine with node on random inputs.

extern "C" {
    // vendor/v8-ieee754/codemode-ieee754.cc (build.rs).
    fn codemode_v8_ieee754(op: i32, a: f64, b: f64) -> f64;
    // vendor/arm-pow/codemode-pow.c: twice on x86_64, once on aarch64 (build.rs).
    fn codemode_pow_generic(x: f64, y: f64) -> f64;
    #[cfg(target_arch = "x86_64")]
    fn codemode_pow_fma(x: f64, y: f64) -> f64;
}

/// Reads the CPU features once, at the start, before the sandbox.
pub fn init() {
    fma_pow();
}

/// glibc (sysdeps/x86_64/fpu/multiarch/ifunc-fma.h) takes __pow_fma when FMA and AVX2 are usable.
#[cfg(target_arch = "x86_64")]
fn fma_pow() -> bool {
    static FMA: std::sync::OnceLock<bool> = std::sync::OnceLock::new();
    *FMA.get_or_init(|| std::arch::is_x86_feature_detected!("fma") && std::arch::is_x86_feature_detected!("avx2"))
}

/// glibc on aarch64 has one pow, built with fmadd contraction (build.rs).
#[cfg(not(target_arch = "x86_64"))]
fn fma_pow() -> bool {
    false
}

/// The hook `codemode_math` of the quickjs.c patch. Operation 20 is pow; the
/// others are the numbers of codemode-ieee754.cc.
pub extern "C" fn v8_math(op: i32, a: f64, b: f64) -> f64 {
    if op == 20 {
        return pow(a, b);
    }
    unsafe { codemode_v8_ieee754(op, a, b) }
}

/// V8 math::pow on Linux.
fn pow(x: f64, y: f64) -> f64 {
    if y.is_nan() {
        return f64::NAN;
    }
    if y.is_infinite() && (x == 1.0 || x == -1.0) {
        return f64::NAN;
    }
    let x = if x.is_nan() { f64::NAN } else { x };
    if y == 2.0 {
        return x * x;
    }
    if y == 0.5 {
        return if x.is_infinite() { f64::INFINITY } else { (x + 0.0).sqrt() };
    }
    #[cfg(target_arch = "x86_64")]
    if fma_pow() {
        return unsafe { codemode_pow_fma(x, y) };
    }
    unsafe { codemode_pow_generic(x, y) }
}
