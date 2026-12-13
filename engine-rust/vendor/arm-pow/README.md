# arm-pow

`pow` of the ARM optimized-routines, as musl 1.2 has it (`src/math/pow.c`,
`pow_data.c`, `exp_data.c`; MIT, see `COPYRIGHT.musl`). glibc 2.28 and later
has the same code. `libm.h` is a small shim in place of musl's internal header.

V8 on Linux computes `Math.pow` and `**` with `std::pow` of the C library (flag
`use_std_math_pow`). glibc on x86_64 picks one of two builds of this code at
load time: `__pow_fma` (built with `-mfma -mavx2`) when the CPU has FMA and
AVX2, else the generic build. The two give other doubles for about 1 input in
2000. build.rs builds both with gcc (`codemode_pow_generic`,
`codemode_pow_fma`), also for the musl engine, and src/v8math.rs picks one as
glibc does. clang (zig cc) places the FMA contractions in other places: its
FMA build differs from glibc for 5 inputs in 20,000,000.

Measured with the archives of both engine builds: 20,000,000 random inputs, 0
differences against glibc 2.44 with FMA, and 0 with FMA turned off
(`GLIBC_TUNABLES=glibc.cpu.hwcaps=-AVX2,-FMA`).
