// codemode: a C entry to the Math functions of V8 14.6 (node 26), src/base/ieee754.cc as V8 has
// it, built without V8_USE_LIBM_TRIG_FUNCTIONS (node's build does not set it): fdlibm sin and cos.
#include "src/base/ieee754.h"

extern "C" double codemode_v8_ieee754(int op, double a, double b) {
  namespace m = v8::base::ieee754;
  switch (op) {
    case 0: return m::acos(a);
    case 1: return m::asin(a);
    case 2: return m::atan(a);
    case 3: return m::cos(a);
    case 4: return m::exp(a);
    case 5: return m::log(a);
    case 6: return m::sin(a);
    case 7: return m::tan(a);
    case 8: return m::cosh(a);
    case 9: return m::sinh(a);
    case 10: return m::tanh(a);
    case 11: return m::acosh(a);
    case 12: return m::asinh(a);
    case 13: return m::atanh(a);
    case 14: return m::expm1(a);
    case 15: return m::log1p(a);
    case 16: return m::log2(a);
    case 17: return m::log10(a);
    case 18: return m::cbrt(a);
    case 19: return m::atan2(a, b);
    default: return __builtin_nan("");
  }
}
