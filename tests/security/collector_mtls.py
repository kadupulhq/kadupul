# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later
"""Exercise the opt-in collector listener against an isolated PHP-FPM probe."""

import json
import os
import shutil
import socket
import ssl
import subprocess
import tempfile
import time
from contextlib import contextmanager
from http.client import HTTPResponse, RemoteDisconnected
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
TEMPLATE = ROOT / "deployment/collector/apache.conf"
ROUTE = "/collector/v1/samples"
HOST = "127.0.0.1"
HTTPD = os.environ.get("HTTPD") or shutil.which("httpd") or "apache2"
FPM = os.environ.get("PHP_FPM", "php-fpm")
MODULES = Path(
    os.environ.get(
        "APACHE_MODULES",
        "/usr/libexec/apache2"
        if os.uname().sysname == "Darwin"
        else "/usr/lib/apache2/modules",
    )
)
ENV = {"PATH": os.environ["PATH"]}
SPOOFED = {
    "X-Kadupul-Collector-ID": "other",
    "Kadupul-Collector-Id": "other",
    "SSL-Client-Verify": "SUCCESS",
    "X-Forwarded-Client-Cert": "other",
    "X-Forwarded-For": "192.0.2.1",
    "Forwarded": "for=192.0.2.1",
    "Authorization": "ignored",
    "Cookie": "unused=1",
}


def certificates(root):
    def issue(name, subject, issuer=None, usage=None):
        key = [
            "-new",
            "-newkey",
            "ec",
            "-pkeyopt",
            "ec_paramgen_curve:prime256v1",
            "-nodes",
            "-keyout",
            name + ".key",
            "-subj",
            subject,
        ]
        if issuer is None:
            subprocess.run(
                [
                    "openssl",
                    "req",
                    *key,
                    "-x509",
                    "-days",
                    "1",
                    "-out",
                    name + ".crt",
                    "-addext",
                    "basicConstraints=critical,CA:TRUE,pathlen:0",
                    "-addext",
                    "keyUsage=critical,keyCertSign,cRLSign",
                    "-addext",
                    "subjectKeyIdentifier=hash",
                ],
                cwd=root,
                check=True,
                env=ENV,
            )
            return
        subprocess.run(
            ["openssl", "req", *key, "-out", name + ".csr"],
            cwd=root,
            check=True,
            env=ENV,
        )
        (root / "extensions").write_text(
            "basicConstraints=critical,CA:FALSE\nsubjectKeyIdentifier=hash\nauthorityKeyIdentifier=keyid:always\n"
            "extendedKeyUsage=" + usage + "\n"
        )
        subprocess.run(
            [
                "openssl",
                "x509",
                "-req",
                "-days",
                "1",
                "-in",
                name + ".csr",
                "-out",
                name + ".crt",
                "-CA",
                issuer + ".crt",
                "-CAkey",
                issuer + ".key",
                "-CAcreateserial",
                "-extfile",
                "extensions",
            ],
            cwd=root,
            check=True,
            env=ENV,
        )
        purpose = "sslserver" if usage.startswith("serverAuth") else "sslclient"
        subprocess.run(
            [
                "openssl",
                "verify",
                "-x509_strict",
                "-purpose",
                purpose,
                "-CAfile",
                issuer + ".crt",
                name + ".crt",
            ],
            cwd=root,
            check=True,
            env=ENV,
        )

    issue("collectors", "/CN=Test collectors")
    issue("servers", "/CN=Test servers")
    issue(
        "server", "/CN=localhost", "servers", "serverAuth\nsubjectAltName=IP:127.0.0.1"
    )
    issue("valid", "/CN=site-2", "collectors", "clientAuth")
    issue("wrong-ca", "/CN=site-2", "servers", "clientAuth")
    issue("invalid", "/CN=invalid id", "collectors", "clientAuth")
    issue("multiple", "/CN=site-2/CN=other", "collectors", "clientAuth")


@contextmanager
def service(root, command, ready):
    with subprocess.Popen(
        command, cwd=root, env=ENV, start_new_session=True
    ) as process:
        try:
            for _ in range(100):
                if process.poll() is not None:
                    break
                if ready():
                    yield
                    return
                time.sleep(0.05)
            raise RuntimeError(
                f"{command[0]} failed to start. {root.joinpath('errors').read_text()}"
            )
        finally:
            process.terminate()
            process.wait(timeout=5)


def listener(root, network):
    with socket.socket() as sock:
        sock.bind((HOST, 0))
        port = sock.getsockname()[1]
    modules = (
        "mpm_event",
        "unixd",
        "authz_core",
        "ssl",
        "headers",
        "rewrite",
        "proxy",
        "proxy_fcgi",
    )
    loading = "\n".join(
        f"LoadModule {name}_module {MODULES}/mod_{name}.so"
        for name in modules
        if (MODULES / f"mod_{name}.so").exists()
    )
    config = root / "httpd.conf"
    config.write_text(
        f'''ServerRoot "{root}"
{loading}
ServerName localhost
DefaultRuntimeDir "{root}"
Mutex file:{root} default
ErrorLog "{root}/errors"
PidFile "{root}/httpd.pid"
Define CollectorListen {HOST}:{port}
Define CollectorHost localhost
Define CollectorEmptyRoot {root}/empty
Define CollectorNetwork {network}
Define CollectorTLS {root}
Define CollectorSocket {root}/private.sock
'''
        + TEMPLATE.read_text().replace(
            "/opt/kadupul-collector/intake.php", str(root / "intake.php")
        )
    )
    subprocess.run([HTTPD, "-t", "-f", config], cwd=root, env=ENV, check=True)

    def ready():
        with socket.socket() as probe:
            return probe.connect_ex((HOST, port)) == 0

    return port, service(root, [HTTPD, "-X", "-f", config], ready)


def exercise(root, port, allow):
    def request(
        client="valid",
        path=ROUTE,
        method="POST",
        body=b"{}",
        *,
        chunked=False,
        ca="servers",
    ):
        tls = ssl.create_default_context(cafile=str(root / (ca + ".crt")))
        if client:
            tls.load_cert_chain(root / (client + ".crt"), root / (client + ".key"))

        # Send exact HTTP/1.1 framing so the client cannot normalize a chunked
        # probe into a fixed-length request or follow a redirect.
        headers = {
            "Host": f"{HOST}:{port}",
            "Content-Type": "application/json",
            **SPOOFED,
        }
        if chunked:
            headers["Transfer-Encoding"] = "chunked"
            body = f"{len(body):x}\r\n".encode("ascii") + body + b"\r\n0\r\n\r\n"
        else:
            headers["Content-Length"] = str(len(body))
        lines = [f"{method} {path} HTTP/1.1"]
        lines.extend(f"{key}: {value}" for key, value in headers.items())
        request_bytes = ("\r\n".join(lines) + "\r\n\r\n").encode("ascii") + body
        with (
            socket.create_connection((HOST, port), timeout=5) as sock,
            tls.wrap_socket(sock, server_hostname=HOST) as stream,
        ):
            stream.sendall(request_bytes)
            with HTTPResponse(stream) as response:
                response.begin()
                return response.status, response.read()

    if not allow:
        if request()[0] != 403:
            raise AssertionError("Forwarded headers overrode the denied peer network")
        return
    status, data = request()
    if status != 200 or json.loads(data) != [
        "site-2",
        "SUCCESS",
        ROUTE,
        "application/json",
        2,
        [],
    ]:
        raise AssertionError(f"Unexpected FPM request: {status} {data!r}")
    status, data = request(body=b" " * 65536)
    if status != 200 or json.loads(data)[4] != 65536:
        raise AssertionError("A permitted 65536-byte batch did not reach FPM intact")
    status, _ = request(body=b" " * 65537)
    if status != 413:
        raise AssertionError(f"Expected HTTP 413 above 65536 bytes, got {status}")
    status, _ = request(chunked=True)
    if status != 411:
        raise AssertionError(f"Expected HTTP 411 for chunked input, got {status}")
    try:
        request(ca="collectors")
    except ssl.SSLCertVerificationError:
        pass
    else:
        raise AssertionError("Client trusted a server outside its configured CA")
    for client in (None, "wrong-ca"):
        try:
            request(client)
        except (ssl.SSLError, RemoteDisconnected, ConnectionResetError):
            continue
        raise AssertionError(f"Expected TLS rejection for {client}")
    for client in ("invalid", "multiple"):
        if request(client)[0] != 403:
            raise AssertionError(f"Accepted invalid identity: {client}")
    for path, method in [
        ("/", "POST"),
        (ROUTE, "GET"),
        (ROUTE + "/extra", "POST"),
        (ROUTE + "?collector=other", "POST"),
        ("/intake.php", "POST"),
    ]:
        if request(path=path, method=method)[0] != 403:
            raise AssertionError(f"Expected denial for {method} {path}")


def main():
    if os.geteuid() == 0:
        raise RuntimeError("Run as an unprivileged user")
    with tempfile.TemporaryDirectory(prefix="collector-", dir="/tmp") as directory:
        root = Path(directory).resolve()
        (root / "empty").mkdir()
        certificates(root)
        (root / "intake.php").write_text(r"""<?php
file_put_contents(__DIR__ . '/requests', '1', FILE_APPEND);
$headers = array_keys(array_filter($_SERVER, static fn($key) => str_starts_with($key, 'HTTP_')
    && $key !== 'HTTP_HOST' && $key !== 'HTTP_ACCEPT_ENCODING', ARRAY_FILTER_USE_KEY));
echo json_encode([$_SERVER['KADUPUL_COLLECTOR_ID'], $_SERVER['SSL_CLIENT_VERIFY'],
    $_SERVER['REQUEST_URI'], $_SERVER['CONTENT_TYPE'], strlen(file_get_contents('php://input')), $headers], JSON_THROW_ON_ERROR);
""")
        (root / "fpm.conf").write_text(f"""[global]
error_log = {root}/errors
[probe]
listen = {root}/private.sock
listen.mode = 0600
clear_env = yes
pm = static
pm.max_children = 1
""")
        with service(
            root,
            [FPM, "-n", "-F", "-y", root / "fpm.conf"],
            (root / "private.sock").is_socket,
        ):
            for network, allow in [("127.0.0.1/32", True), ("192.0.2.0/24", False)]:
                port, apache = listener(root, network)
                with apache:
                    exercise(root, port, allow)
        if (root / "requests").read_text() != "11":
            raise AssertionError("Unexpected request reached the PHP-FPM socket")
    print("Collector mTLS, identity isolation, peer network and route checks passed.")


if __name__ == "__main__":
    main()
