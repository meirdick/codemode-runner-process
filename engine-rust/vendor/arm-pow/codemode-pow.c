/* codemode: pow of the ARM optimized-routines (musl 1.2 src/math/pow.c, MIT), the code of glibc
   2.28 and later. Built twice by build.rs, as glibc builds it on x86_64: a generic copy and a copy
   with FMA and AVX2 (glibc __pow_fma). src/v8math.rs picks the copy that glibc would pick on this
   CPU, so Math.pow gives the double of node on glibc on the same CPU (rule 13.11). */
#include <math.h>
#include <stdint.h>
#define pow CODEMODE_POW_NAME
#include "pow.c"
