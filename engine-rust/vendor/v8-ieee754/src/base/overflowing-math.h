// codemode shim: the V8 base helper that src/base/ieee754.cc uses (V8 src/base/overflowing-math.h).
#ifndef CODEMODE_V8_BASE_OVERFLOWING_MATH_H_
#define CODEMODE_V8_BASE_OVERFLOWING_MATH_H_
#include <limits>
#include <type_traits>
namespace v8 {
namespace base {
template <typename signed_type>
inline signed_type NegateWithWraparound(signed_type a) {
  static_assert(std::is_signed<signed_type>::value, "signed only");
  if (a == std::numeric_limits<signed_type>::min()) return a;
  return -a;
}
template <typename signed_type>
inline signed_type SubWithWraparound(signed_type a, signed_type b) {
  static_assert(std::is_signed<signed_type>::value, "signed only");
  using unsigned_type = typename std::make_unsigned<signed_type>::type;
  return static_cast<signed_type>(static_cast<unsigned_type>(a) - static_cast<unsigned_type>(b));
}
}  // namespace base
}  // namespace v8
#endif
