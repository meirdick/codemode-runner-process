#!/usr/bin/env bash
# Build the engine (contract 1, engine protocol 2) and copy it to ../bin.
# Usage: engine-rust/build.sh                    -> bin/codemode-engine       (glibc, this CPU)
#        engine-rust/build.sh --musl             -> bin/codemode-engine-musl  (static, this CPU)
#        engine-rust/build.sh --musl --arch=aarch64
#                                                -> bin/codemode-engine-aarch64-musl on another
#                                                   CPU (cross build with cargo-zigbuild)
#        engine-rust/build.sh --checksums <file>...
#                                                -> no build: the lines of src/EngineChecksums.php
#                                                   for built files
#        engine-rust/build.sh --pin <file>...    -> no build: write those lines into
#                                                   src/EngineChecksums.php (or the file that
#                                                   CODEMODE_CHECKSUMS_PHP names). A line of the
#                                                   same asset is replaced; a new asset is added.
# --musl needs `rustup target add <cpu>-unknown-linux-musl` and zig (the C and C++ compiler for
# QuickJS and vendor/v8-ieee754). vendor/arm-pow is built with gcc of this CPU. A cross build
# takes CODEMODE_POW_CC, default zig cc for the target CPU: that is good for a test build only
# (DISTRIBUTION.md).
# Each build prints its SHA-256, `--version`, and its line for src/EngineChecksums.php.
# Run it from any directory. Cargo builds in $CARGO_TARGET_DIR, default
# ${XDG_CACHE_HOME:-~/.cache}/codemode/engine-target (outside the package, so not in vendor/).
# --locked: the crate versions of Cargo.lock; Cargo downloads a crate only when it is not cached.
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"

# The asset name of a built engine, from its ELF header: the CPU (e_machine) and the C library
# (a static file has no PT_INTERP program header). Only 64-bit little-endian ELF files.
asset_name() {
  local file="$1" magic machine phoff phentsize phnum i type cpu libc
  [[ -f "$file" ]] || { echo "build.sh: no file $file" >&2; return 1; }
  magic="$(od -An -tx1 -N4 "$file" | tr -d ' \n')"
  [[ "$magic" == "7f454c46" ]] || { echo "build.sh: $file is not an ELF file" >&2; return 1; }
  [[ "$(od -An -tu1 -j4 -N1 "$file" | tr -d ' ')" == "2" && "$(od -An -tu1 -j5 -N1 "$file" | tr -d ' ')" == "1" ]] \
    || { echo "build.sh: $file is not a 64-bit little-endian ELF file" >&2; return 1; }
  machine="$(od -An -tu2 -j18 -N2 "$file" | tr -d ' ')"
  case "$machine" in
    62) cpu=x86_64 ;;
    183) cpu=aarch64 ;;
    *) echo "build.sh: $file is for ELF machine $machine, not x86_64 or aarch64" >&2; return 1 ;;
  esac
  phoff="$(od -An -tu8 -j32 -N8 "$file" | tr -d ' ')"
  phentsize="$(od -An -tu2 -j54 -N2 "$file" | tr -d ' ')"
  phnum="$(od -An -tu2 -j56 -N2 "$file" | tr -d ' ')"
  libc=musl
  for ((i = 0; i < phnum; i++)); do
    type="$(od -An -tu4 -j$((phoff + i * phentsize)) -N4 "$file" | tr -d ' ')"
    if [[ "$type" == "3" ]]; then libc=gnu; fi
  done
  echo "codemode-engine-$cpu-linux-$libc"
}

# One line of EngineChecksums::SHA256 for a built file.
checksum_line() {
  local file="$1" name sum
  name="$(asset_name "$file")"
  sum="$(sha256sum "$file" | cut -d' ' -f1)"
  printf "        '%s' => '%s',\n" "$name" "$sum"
}

# Write the line of each file into EngineChecksums::SHA256.
pin() {
  local php="${CODEMODE_CHECKSUMS_PHP:-$here/../src/EngineChecksums.php}" file name sum
  grep -q "^    public const SHA256 = \[$" "$php" || { echo "build.sh: no SHA256 list in $php" >&2; return 1; }
  for file in "$@"; do
    name="$(asset_name "$file")"
    sum="$(sha256sum "$file" | cut -d' ' -f1)"
    if grep -q "^        '$name' => '[0-9a-f]\{64\}',$" "$php"; then
      sed -i "s|^        '$name' => '[0-9a-f]\{64\}',$|        '$name' => '$sum',|" "$php"
    else
      sed -i "/^    public const SHA256 = \[$/,/^    \];$/ s|^    \];$|        '$name' => '$sum',\n    ];|" "$php"
    fi
    echo "Pinned $name $sum in $php"
  done
}

musl=0
host_arch="$(uname -m)"
[[ "$host_arch" == "arm64" ]] && host_arch=aarch64
arch="$host_arch"
while [[ $# -gt 0 ]]; do
  case "$1" in
    --checksums)
      shift
      [[ $# -gt 0 ]] || { echo "build.sh: --checksums needs one or more files" >&2; exit 1; }
      for file in "$@"; do checksum_line "$file"; done
      exit 0
      ;;
    --pin)
      shift
      [[ $# -gt 0 ]] || { echo "build.sh: --pin needs one or more files" >&2; exit 1; }
      pin "$@"
      exit 0
      ;;
    --musl) musl=1 ;;
    --arch=x86_64 | --arch=aarch64) arch="${1#--arch=}" ;;
    *) echo "build.sh: unknown argument $1. Usage: build.sh [--musl] [--arch=x86_64|aarch64] | build.sh --checksums <file>... | build.sh --pin <file>..." >&2; exit 1 ;;
  esac
  shift
done
if [[ "$arch" != "$host_arch" && "$musl" != 1 ]]; then
  echo "build.sh: a build for another CPU must be a --musl build" >&2
  exit 1
fi

export CARGO_TARGET_DIR="${CARGO_TARGET_DIR:-${XDG_CACHE_HOME:-$HOME/.cache}/codemode/engine-target}"
mkdir -p "$here/../bin"
if [[ "$musl" == 1 ]]; then
  target="$arch-unknown-linux-musl"
  triple_var="${target//-/_}"
  cc_var="CC_$triple_var" cxx_var="CXX_$triple_var" ar_var="AR_$triple_var"
  if [[ -z "${!cc_var:-}" ]]; then
    # zig cc as the musl C compiler. Drop the --target flag that the cc crate adds; zig gets its own.
    wrappers="$CARGO_TARGET_DIR/zigcc-$arch"
    mkdir -p "$wrappers"
    printf '#!/usr/bin/env bash\nargs=()\nfor a in "$@"; do case "$a" in --target=*|-target) ;; *) args+=("$a") ;; esac; done\nexec zig cc -target %s-linux-musl "${args[@]}"\n' "$arch" > "$wrappers/cc-musl"
    printf '#!/usr/bin/env bash\nargs=()\nfor a in "$@"; do case "$a" in --target=*|-target) ;; *) args+=("$a") ;; esac; done\nexec zig c++ -target %s-linux-musl "${args[@]}"\n' "$arch" > "$wrappers/cxx-musl"
    printf '#!/usr/bin/env bash\nexec zig ar "$@"\n' > "$wrappers/ar-musl"
    chmod +x "$wrappers/cc-musl" "$wrappers/cxx-musl" "$wrappers/ar-musl"
    export "$cc_var=$wrappers/cc-musl" "$cxx_var=$wrappers/cxx-musl" "$ar_var=$wrappers/ar-musl"
  fi
  if [[ "$arch" == "$host_arch" ]]; then
    cargo build --release --locked --manifest-path "$here/Cargo.toml" --target "$target"
    out="$here/../bin/codemode-engine-musl"
  else
    export CODEMODE_POW_CC="${CODEMODE_POW_CC:-${!cc_var}}"
    cargo zigbuild --release --locked --manifest-path "$here/Cargo.toml" --target "$target"
    out="$here/../bin/codemode-engine-$arch-musl"
  fi
  built="$CARGO_TARGET_DIR/$target/release/codemode-engine"
else
  cargo build --release --locked --manifest-path "$here/Cargo.toml"
  out="$here/../bin/codemode-engine"
  built="$CARGO_TARGET_DIR/release/codemode-engine"
fi
# Copy, then rename: a process that runs the old file at this moment keeps it, and no process
# sees half a file.
cp "$built" "$out.tmp.$$"
chmod 755 "$out.tmp.$$"
mv -f "$out.tmp.$$" "$out"
sha256sum "$out"
if [[ "$arch" == "$host_arch" ]]; then
  "$out" --version
fi
echo "Line for src/EngineChecksums.php:"
checksum_line "$out"
