// codemode shim: the few V8 base macros that src/base/ieee754.cc uses.
#ifndef CODEMODE_V8_BASE_MACROS_H_
#define CODEMODE_V8_BASE_MACROS_H_
#include <cstdint>
#include <cstring>
#define V8_WARN_UNUSED_RESULT
#define V8_INLINE inline
namespace v8 {
namespace base {
template <class Dest, class Source>
inline Dest bit_cast(const Source& source) {
  static_assert(sizeof(Dest) == sizeof(Source), "bit_cast needs types of one size");
  Dest dest;
  std::memcpy(&dest, &source, sizeof(dest));
  return dest;
}
inline double Divide(double x, double y) { return x / y; }
}  // namespace base
}  // namespace v8
#endif
