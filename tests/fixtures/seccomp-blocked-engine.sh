#!/bin/sh
# Starts the rust engine in a systemd user scope whose own filter denies seccomp(2),
# like a container or kernel that has no seccomp. The engine must not run then.
export XDG_RUNTIME_DIR="/run/user/$(id -u)"
exec systemd-run --user --pipe --quiet -p 'SystemCallFilter=~seccomp' -p SystemCallErrorNumber=EPERM \
  "$(dirname "$0")/../../bin/codemode-engine"
