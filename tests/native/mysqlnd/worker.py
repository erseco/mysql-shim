"""Run one private PHP-FPM pool. Arguments are php-fpm, the plugin and the installed library."""
import json
import os
from pathlib import Path
import shutil
import socket
import struct
import subprocess
import sys
import tempfile
import time


def record(kind, data=b''):
    return struct.pack('!BBHHBB', 1, kind, 1, len(data), 0, 0) + data


def request(sock):
    env = {
        'SCRIPT_FILENAME': str(sock.parent / 'worker.php'),
        'REQUEST_METHOD': 'GET', 'SCRIPT_NAME': '/worker.php', 'REQUEST_URI': '/worker.php',
        'SERVER_PROTOCOL': 'HTTP/1.1', 'REMOTE_ADDR': '127.0.0.1',
    }
    params = bytearray()
    for key, value in env.items():
        name, content = key.encode(), value.encode()
        if max(len(name), len(content)) >= 128:
            raise ValueError('Choose a shorter temporary path')
        params.extend(bytes([len(name), len(content)]) + name + content)
    with socket.socket(socket.AF_UNIX) as client:
        client.settimeout(30)
        client.connect(str(sock))
        client.sendall(record(1, struct.pack('!HB5x', 1, 0)) + record(4, params) + record(4) + record(5))
        body = b''
        with client.makefile('rb') as reply:
            while True:
                _, kind, _, size, padding, _ = struct.unpack('!BBHHBB', reply.read(8))
                part = reply.read(size)
                reply.read(padding)
                if kind == 6:
                    body += part
                if kind == 7 and part:
                    raise RuntimeError('Worker wrote to FastCGI stderr')
                if kind == 3:
                    return json.loads(body.split(b'\r\n\r\n', 1)[1])


fpm, module, dist = sys.argv[1:]
src = Path(__file__).parent
with tempfile.TemporaryDirectory() as work:
    root = Path(work).resolve()
    for name in ('worker.php', 'Session.php'):
        shutil.copy(src / name, root)
    shutil.copytree(dist, root / 'dist')
    sock = root / 'fpm.sock'
    config = root / 'fpm.conf'
    config.write_text(f"""[global]
error_log = {root}/log
[lab]
listen = {sock}
listen.mode = 0600
pm = static
pm.max_children = 1
clear_env = yes
""")
    process = subprocess.Popen(
        [fpm, '-y', str(config), '-F', '-d', 'extension=' + str(Path(module).resolve()),
         '-d', 'mysqli.allow_persistent=0', '-d', 'opcache.enable=1'],
        env={**os.environ, 'MYSQL_SQLITE_BRIDGE_FPM_TEST': '1'},
    )
    try:
        until = time.monotonic() + 15
        while not sock.exists():
            if process.poll() is not None or time.monotonic() > until:
                raise RuntimeError('Private FPM pool failed to start')
            time.sleep(0.05)
        results = [request(sock) for _ in range(30)]
        if results != [[results[0][0], i, str(i + 1)] for i in range(1, 31)]:
            raise RuntimeError('Worker restart, leaked transaction or wrong driver response')
        print('PASS 30 requests, one PHP-FPM worker, two frontends, shutdown rollback')
    finally:
        process.terminate()
        process.wait(timeout=45)
