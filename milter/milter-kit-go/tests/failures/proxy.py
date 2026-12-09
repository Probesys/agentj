"""Test-only framed Milter proxy: deterministic cuts during capture or replay."""
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import json
import socket
import socketserver
import struct
import sys
import threading
import urllib.request

lock = threading.Condition()
state = dict(mode='normal', held=False)


def read(connection, size):
    value = b''
    while len(value) < size:
        chunk = connection.recv(size-len(value))
        if not chunk:
            raise EOFError()
        value += chunk
    return value


class Control(BaseHTTPRequestHandler):
    def do_GET(self):
        with lock:
            value = dict(state)
        self.send_response(200)
        self.end_headers()
        self.wfile.write(json.dumps(value).encode())

    def do_POST(self):
        value = json.loads(self.rfile.read(int(self.headers['Content-Length'])))
        assert value['mode'] in ('normal', 'capture', 'replay', 'abort')
        with lock:
            state.update(mode=value['mode'], held=False)
            lock.notify_all()
        self.do_GET()

    def log_message(self, *_):
        pass


class Proxy(socketserver.BaseRequestHandler):
    def handle(self):
        upstream = socket.create_connection(('milter', 9999), timeout=10)
        upstream.settimeout(None)
        def copy(source, target, expected, direction):
            try:
                while True:
                    prefix = read(source, 4)
                    size = struct.unpack('!I', prefix)[0]
                    if not 1 <= size <= 1048576:
                        raise ValueError('unbounded fixture frame')
                    body = read(source, size)
                    target.sendall(prefix+body)
                    with lock:
                        if body[:1] == expected and state['mode'] == direction and not state['held']:
                            state['held'] = True
                            lock.notify_all()
                            lock.wait_for(lambda: state['mode'] in ('normal', 'abort'), timeout=45)
                            if state['mode'] != 'normal':
                                raise EOFError()
            except (EOFError, OSError, ValueError):
                for connection in (source, target):
                    try:
                        connection.shutdown(socket.SHUT_RDWR)
                    except OSError:
                        pass
        forward = threading.Thread(target=copy, args=(self.request, upstream, b'B', 'capture'), daemon=True)
        forward.start()
        copy(upstream, self.request, b'b', 'replay')
        upstream.close()
        forward.join(timeout=2)


if len(sys.argv) > 1:
    if sys.argv[1] == 'state':
        print(urllib.request.urlopen('http://127.0.0.1:8081').read().decode())
    else:
        request = urllib.request.Request('http://127.0.0.1:8081', json.dumps(dict(mode=sys.argv[1])).encode(), method='POST')
        print(urllib.request.urlopen(request).read().decode())
else:
    server = socketserver.ThreadingTCPServer(('0.0.0.0', 9998), Proxy)
    server.daemon_threads = True
    threading.Thread(target=server.serve_forever, daemon=True).start()
    ThreadingHTTPServer(('127.0.0.1', 8081), Control).serve_forever()
