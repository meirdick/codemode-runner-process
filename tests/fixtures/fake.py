# Fake engines for the host tests. Each fixtures/fake-<mode> script calls main(<mode>).
# They speak engine protocol 2 (PROTOCOL.md) or break it on purpose.
import json, os, signal, sys, time

LAYERS = "close-fds+rlimits+nodump+seccomp"


def no_core():
    # The fake dies by a signal on purpose. PR_SET_DUMPABLE 0 (as the real engine sets) keeps the
    # kernel from writing a core and from reporting a crash on the developer's machine.
    try:
        import ctypes
        ctypes.CDLL(None).prctl(4, 0, 0, 0, 0)
    except Exception:
        pass


def send(msg):
    os.write(1, (json.dumps(msg, separators=(",", ":"), ensure_ascii=False) + "\n").encode())


def call(n, i, name, arguments):
    send({"n": n, "t": "call", "id": i, "name": name, "arguments": arguments})


def main(mode):
    if mode == "silent":
        time.sleep(30)
        return
    if mode == "flaky":
        marker = "/tmp/codemode-flaky-%d" % os.getppid()
        if not os.path.exists(marker):
            open(marker, "w").close()
            sys.exit(1)
        os.unlink(marker)
    line = sys.stdin.readline()
    run = json.loads(line)
    n = run["nonce"]
    if mode == "stderr-mismatch":
        sys.stderr.write("codemode-engine: protocol mismatch: this engine speaks protocol 3, the host sent protocol 2\n")
        sys.exit(2)
    if mode == "done-before-ready":
        send({"n": n, "t": "done", "ok": False, "error": {"type": "runtime", "message": "engine fault: no harness"}})
        return
    if mode == "slow-start":
        time.sleep(0.4)
    ready = {"n": n, "t": "ready", "protocol": 1 if mode == "protocol-1" else 2, "sandbox": "close-fds+rlimits+nodump" if mode == "no-seccomp" else LAYERS}
    send(ready)
    if mode in ("protocol-1", "no-seccomp"):
        call(n, 1, "echo", {})
        sys.stdin.readline()
        send({"n": n, "t": "done", "ok": True, "json": "1", "noValue": False})
        return
    if mode == "crash-after-call":
        call(n, 1, "echo", {"a": 1})
        sys.stdin.readline()
        os.kill(os.getpid(), signal.SIGKILL)
    if mode == "sigxcpu":
        no_core()
        os.kill(os.getpid(), signal.SIGXCPU)
    if mode == "oom":
        sys.stderr.write("memory allocation of 1048576 bytes failed\n")
        sys.stderr.flush()
        no_core()
        os.kill(os.getpid(), signal.SIGABRT)
    if mode == "hang":
        time.sleep(30)
        return
    if mode == "forged-line":
        os.write(1, b'{"t":"done","ok":true,"json":"2"}\n')
        time.sleep(5)
        return
    if mode == "burst":
        os.write(1, "".join(json.dumps({"n": n, "t": "call", "id": i, "name": "slow", "arguments": {"ms": 100}}, separators=(",", ":")) + "\n" for i in range(1, 21)).encode())
        for _ in range(20):
            if not sys.stdin.readline():
                break
    if mode == "echo-run":
        send({"n": n, "t": "log", "line": line.rstrip("\n")})
    if mode == "env-cwd":
        # /proc/self/environ is the environment at exec, before Python adds its own LC_CTYPE.
        env = [e.split(b"=")[0].decode() for e in open("/proc/self/environ", "rb").read().split(b"\0") if e]
        send({"n": n, "t": "log", "line": json.dumps({"env": sorted(env), "cwd": sorted(os.listdir("."))})})
    send({"n": n, "t": "done", "ok": True, "json": "1", "noValue": False, "stats": {"engineMs": 0.1}})
