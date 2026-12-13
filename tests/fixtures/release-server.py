# A local stand-in for the release server of the engine, for tests/Feature/DownloadTest.php.
# Usage: python3 -I release-server.py <engine file>
# It binds 127.0.0.1 on a free port (never 8787), prints the port on one line, and serves
# /<case>/engine-v<version>/<asset>. The first path part picks the behavior.
import os, socket, sys, threading, time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

ENGINE = open(sys.argv[1], "rb").read()


class Handler(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.0"

    def log_message(self, *args):
        pass

    def body(self, data, length=None):
        self.send_response(200)
        self.send_header("Content-Type", "application/octet-stream")
        if length is not None:
            self.send_header("Content-Length", str(length))
        self.end_headers()
        self.wfile.write(data)

    def do_GET(self):
        parts = self.path.split("/")
        case = parts[1] if len(parts) > 1 else ""
        asset = "/".join(parts[2:])
        if not asset.startswith("engine-v") or "/codemode-engine-" not in asset:
            self.send_error(404)
            return
        if case == "good":
            self.body(ENGINE, len(ENGINE))
        elif case == "wrong":
            changed = ENGINE + b"\0"
            self.body(changed, len(changed))
        elif case == "missing":
            self.send_error(404)
        elif case == "truncated":
            self.body(ENGINE[: len(ENGINE) // 2], len(ENGINE))
        elif case == "huge-declared":
            # Declares 64 MiB and sends a little: the client must stop at the header.
            self.body(b"\0" * 1024, 64 * 1024 * 1024)
        elif case == "huge-stream":
            # No length: 8 MiB of data until the connection closes.
            self.send_response(200)
            self.end_headers()
            for _ in range(8 * 16):
                try:
                    self.wfile.write(b"\0" * 65536)
                except OSError:
                    return
        elif case == "redirect-http":
            self.send_response(302)
            self.send_header("Location", "http://127.0.0.1:%d/good/%s" % (self.server.server_port, asset))
            self.send_header("Content-Length", "0")
            self.end_headers()
        elif case == "redirect-good":
            self.send_response(302)
            self.send_header("Location", "/good/%s" % asset)
            self.send_header("Content-Length", "0")
            self.end_headers()
        elif case == "slow":
            self.send_response(200)
            self.send_header("Content-Length", str(len(ENGINE)))
            self.end_headers()
            for i in range(0, len(ENGINE), 1024):
                try:
                    self.wfile.write(ENGINE[i : i + 1024])
                    self.wfile.flush()
                except OSError:
                    return
                time.sleep(0.5)
        else:
            self.send_error(404)


def main():
    for _ in range(5):
        server = ThreadingHTTPServer(("127.0.0.1", 0), Handler)
        if server.server_port != 8787:
            break
        server.server_close()
    server.daemon_threads = True
    print(server.server_port, flush=True)
    server.serve_forever()


main()
