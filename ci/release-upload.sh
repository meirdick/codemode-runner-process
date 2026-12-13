#!/usr/bin/env bash
# Upload engine files to the GitHub release of a tag, for .github/workflows/engine.yml.
# Usage: ci/release-upload.sh <tag> <file>...   (gh reads GH_TOKEN and GH_REPO)
#
# A file of a released version never changes, so there is no --clobber. A re-run of the job
# (for example after the aarch64 leg failed and passed on "Re-run failed jobs") finds some
# files on the release already:
#   - a file on the release with the same SHA-256 is not uploaded again;
#   - a file on the release with another SHA-256 stops the script before any upload;
#   - only the missing files are uploaded.
set -euo pipefail

if (($# < 2)); then
  echo "Usage: ci/release-upload.sh <tag> <file>..." >&2
  exit 2
fi
tag="$1"
shift

for file in "$@"; do
  name="$(basename -- "$file")"
  # The name is also a gh download pattern: allow only the characters of an asset name.
  [[ "$name" =~ ^codemode-engine-[a-z0-9_]+-linux-(gnu|musl)$ ]] \
    || { echo "release-upload: $name is not an engine asset name (codemode-engine-<cpu>-linux-<gnu|musl>)." >&2; exit 1; }
  [[ -f "$file" ]] || { echo "release-upload: no file $file." >&2; exit 1; }
done

released="$(gh release view "$tag" --json assets --jq '.assets[].name')"
work="$(mktemp -d)"
trap 'rm -rf -- "$work"' EXIT

missing=()
for file in "$@"; do
  name="$(basename -- "$file")"
  if grep -qxF -- "$name" <<<"$released"; then
    gh release download "$tag" --pattern "$name" --dir "$work"
    ours="$(sha256sum -- "$file" | cut -d' ' -f1)"
    theirs="$(sha256sum -- "$work/$name" | cut -d' ' -f1)"
    if [[ "$ours" != "$theirs" ]]; then
      echo "release-upload: $name is on the release $tag with SHA-256 $theirs, but this build is $ours. A released file never changes: tag a new engine version. Nothing was uploaded." >&2
      exit 1
    fi
    echo "$name is on the release already, with the same SHA-256 ($ours). Not uploaded again."
  else
    missing+=("$file")
  fi
done

if ((${#missing[@]} == 0)); then
  echo "All files are on the release $tag."
  exit 0
fi
gh release upload "$tag" "${missing[@]}"
for file in "${missing[@]}"; do
  echo "Uploaded $(basename -- "$file") to $tag."
done
