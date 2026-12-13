import json
import threading
from collections import Counter
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

hits = Counter()
lock = threading.Lock()
probe = {"consent_token": "synthetic-native-probe"}


class Handler(BaseHTTPRequestHandler):
    def send_json(self, status, value):
        body = json.dumps(value).encode()
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self):
        if self.path == "/state":
            with lock:
                self.send_json(200, dict(hits))
            return
        if self.path == "/target":
            with lock:
                hits["target"] += 1
        self.send_json(404, {})

    def do_POST(self):
        port = self.server.server_port
        body = self.rfile.read(int(self.headers.get("Content-Length", "0")))
        if self.path == "/target":
            with lock:
                hits["target"] += 1
            self.send_json(200, {"ok": True})
            return
        try:
            valid = json.loads(body) == probe
        except (ValueError, UnicodeDecodeError):
            valid = False
        if not valid:
            self.send_json(400, {})
            return
        if self.path == "/seed-cookie" and port == 8765:
            with lock:
                hits["seed-cookie"] += 1
            body = json.dumps({"ok": True}).encode()
            self.send_response(200)
            self.send_header("Content-Type", "application/json")
            self.send_header("Content-Length", str(len(body)))
            self.send_header("Set-Cookie", "signals_probe=synthetic-cookie; Path=/; HttpOnly")
            self.end_headers()
            self.wfile.write(body)
            return
        if self.headers.get("Cookie"):
            with lock:
                hits["cookie-leak"] += 1
        if self.path == "/control":
            with lock:
                hits[f"control:{port}"] += 1
            self.send_json(200, {"ok": True})
            return
        if port == 8765 and self.path in {"/redirect/301", "/redirect/302", "/redirect/303", "/redirect/307", "/redirect/308"}:
            status = int(self.path.rsplit("/", 1)[1])
            with lock:
                hits[f"redirect:{status}"] += 1
            self.send_response(status)
            self.send_header("Location", "http://127.0.0.1:8766/target")
            self.send_header("Content-Length", "0")
            self.end_headers()
            return
        self.send_json(404, {})


target = ThreadingHTTPServer(("127.0.0.1", 8766), Handler)
source = ThreadingHTTPServer(("127.0.0.1", 8765), Handler)
threading.Thread(target=target.serve_forever, daemon=True).start()
source.serve_forever()
