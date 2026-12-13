# v8-ieee754

`src/base/ieee754.cc` and `ieee754.h` of V8 14.6.202.34 (the V8 of node 26),
unchanged. The license of V8 is in `LICENSE.v8`; the code is fdlibm (Sun
Microsystems, see the header of `ieee754.cc`).

The other files are small shims in place of the V8 headers that the file
includes: `macros.h` (`bit_cast`, `Divide`), `overflowing-math.h`
(`NegateWithWraparound`, `SubWithWraparound`), `base-export.h` and
`build_config.h`. `codemode-ieee754.cc` is the C entry that `src/v8math.rs`
calls with an operation number.

node builds V8 without `V8_USE_LIBM_TRIG_FUNCTIONS`, so `sin` and `cos` are
the fdlibm ones of this file (Chromium builds use the glibc copy in V8's
third_party). build.rs compiles it with `-ffp-contract=off` and no FMA, as
V8 is built for x86-64.

Measured: 69004 values (22 functions, `**`, `toString(radix)`, random
inputs), 0 differences against node 26.13 on the glibc and the musl engine.
The package test "gives the V8 double for each Math function" repeats this
with a new seed on each run.
