# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later
"""The disposable stack: database, application copy, web server and daemon.

Nothing is written into the checkout. The application runs from a copy inside
the run directory, which has its own include/config.php, cache and logs.
"""

import http.client
import json
import os
import pathlib
import re
import shutil
import socket
import subprocess
import time

import kgcommon as kg

DB_IMAGE = os.environ.get("KADUPUL_GRAPH_ACCEPT_IMAGE", "mariadb:10.11")


def tool(name):
    """The mise-pinned binary, resolved where the checkout's mise.toml is.

    KADUPUL_GRAPH_ACCEPT_PHP names another PHP binary: CI installs the 8.4
    series through setup-php, whose patch release is not the pinned one.
    """
    if name == "php" and os.environ.get("KADUPUL_GRAPH_ACCEPT_PHP"):
        return os.environ["KADUPUL_GRAPH_ACCEPT_PHP"]
    return kg.run(["mise", "which", name], cwd=kg.ROOT).stdout.strip()


class Database:
    """A throwaway MariaDB container, or the empty database the caller names."""

    def __init__(self, work, php):
        self.work = work
        self.php = php
        self.container = None
        dsn = os.environ.get("KADUPUL_GRAPH_ACCEPT_DSN")
        if dsn:
            parts = dict(p.split("=", 1) for p in dsn.split(":", 1)[-1].split(";") if "=" in p)
            password_file = os.environ["KADUPUL_GRAPH_ACCEPT_PASSWORD_FILE"]
            self.host = parts.get("host", "127.0.0.1")
            self.port = int(parts.get("port", 3306))
            self.name = parts["dbname"]
            self.user = os.environ["KADUPUL_GRAPH_ACCEPT_USER"]
            self.password = pathlib.Path(password_file).read_text().rstrip("\r\n")
            return
        self.host, self.name, self.user = "127.0.0.1", "cacti", "root"
        self.password = kg.new_secret()
        self.container = f"kgraph-accept-{kg.new_secret()[:10]}"
        env = dict(os.environ, MARIADB_ROOT_PASSWORD=self.password)
        # "-e NAME" without a value copies it from this environment.
        kg.run(["docker", "run", "-d", "--name", self.container,
                "-p", "127.0.0.1::3306", "-e", "MARIADB_ROOT_PASSWORD",
                "-e", f"MARIADB_DATABASE={self.name}", DB_IMAGE,
                "--character-set-server=utf8mb4",
                "--collation-server=utf8mb4_unicode_ci"], env=env)
        mapped = kg.run(["docker", "port", self.container, "3306/tcp"]).stdout
        self.port = int(mapped.split()[0].rsplit(":", 1)[1])

    def wait(self):
        if self.container:
            kg.wait_for("MariaDB", lambda: kg.run(
                ["docker", "exec", self.container, "healthcheck.sh",
                 "--connect", "--innodb_initialized"], check=False).returncode == 0,
                timeout=120, interval=1)

    def script(self, *arguments):
        env = dict(os.environ, KG_DB_HOST=self.host, KG_DB_PORT=str(self.port),
                   KG_DB_USER=self.user, KG_DB_PASS=self.password, KG_DB_NAME=self.name)
        return kg.run([self.php, "-d", "memory_limit=512M",
                       kg.ROOT / "tests/graph/lib/database.php", *arguments],
                      env=env).stdout.strip()

    def load(self):
        version = (kg.ROOT / "include/cacti_version").read_text().strip()
        self.script("load", kg.ROOT / "cacti.sql", version)

    def stop(self):
        if self.container:
            kg.run(["docker", "rm", "-f", "-v", self.container], check=False)


class Application:
    """A private copy of the checkout, configured for the run's database."""

    def __init__(self, work, database, php, sockets):
        if not (kg.ROOT / "include/vendor/autoload.php").exists():
            raise RuntimeError(
                "include/vendor is missing: run `mise exec -- composer install` first")
        self.root = work / "app"
        self.php = php
        self.work = work
        self.server = None
        self.log_handle = None
        self.port = None
        self._copy()
        self._configure(database)
        # The web server's environment. The administrative socket belongs to
        # console commands only, also when the caller's shell names one.
        self.env = dict(os.environ)
        self.env.pop("KADUPUL_GRAPH_ADMIN_SOCKET", None)
        self.env.update(APP_SECRET=kg.new_secret(), APP_ENV="prod", APP_DEBUG="0",
                        KADUPUL_GRAPH_SOCKET=str(sockets[0]))
        self.console_env = dict(self.env, KADUPUL_GRAPH_ADMIN_SOCKET=str(sockets[1]))
        # (label, bytes) of everything console commands printed, for the scan.
        self.outputs = []

    def _copy(self):
        listed = kg.run(["git", "-C", kg.ROOT, "ls-files", "-z", "--cached",
                         "--others", "--exclude-standard"]).stdout
        for name in filter(None, listed.split("\0")):
            if name.startswith(("tests/", "include/vendor/", ".worktrees/")):
                continue
            source, target = kg.ROOT / name, self.root / name
            if not source.is_file() and not source.is_symlink():
                continue
            target.parent.mkdir(parents=True, exist_ok=True)
            shutil.copy2(source, target, follow_symlinks=False)
        shutil.copytree(kg.ROOT / "include/vendor", self.root / "include/vendor",
                        symlinks=True)
        for name in ("log", "cache", "rra", "resource", "var"):
            (self.root / name).mkdir(exist_ok=True)

    def _configure(self, database):
        config = (self.root / "include/config.php.dist").read_text()
        # Hosts, names and generated passwords hold no quote or backslash; an
        # external password that does is escaped for a single-quoted string.
        values = {
            "database_hostname": database.host, "database_default": database.name,
            "database_username": database.user, "database_password": database.password,
            "database_port": str(database.port), "url_path": "/",
        }
        for name, value in values.items():
            quoted = "'" + value.replace("\\", "\\\\").replace("'", "\\'") + "'"
            config, count = re.subn(
                rf"^(\${name}\s*=\s*)'[^']*';", lambda m, q=quoted: m.group(1) + q + ";",
                config, flags=re.MULTILINE)
            if count != 1:
                raise RuntimeError(f"config.php.dist has no single ${name} assignment")
        kg.write_secret(self.root / "include/config.php", config)

    def console(self, *arguments, env=None, check=True):
        done = kg.run([self.php, "bin/console", *arguments, "--no-interaction"],
                      cwd=self.root, env=dict(self.console_env, **(env or {})),
                      check=False, timeout=300)
        # The one command whose output is a secret by design is left out.
        printed = done.stderr if arguments[0] == "kadupul:user:api-token-create" \
            else done.stdout + done.stderr
        self.outputs.append((f"output of {arguments[0]}", printed.encode()))
        if check and done.returncode != 0:
            raise RuntimeError(f"{arguments[0]} exited {done.returncode}: "
                               f"{(done.stderr or done.stdout)[-2000:]}")
        return done

    def console_json(self, *arguments, env=None):
        out = self.console(*arguments, env=env).stdout
        start = min((i for i in (out.find("{"), out.find("[")) if i >= 0), default=-1)
        if start < 0:
            raise RuntimeError(f"{arguments[0]} printed no JSON: {out[:500]}")
        return json.JSONDecoder().raw_decode(out[start:])[0]

    def serve(self):
        self.port = kg.free_port()
        self.log_handle = open(self.work / "web.log", "a")
        # Without a router script the built-in server hands unknown paths to
        # public/index.php with PATH_INFO, as a front controller expects.
        self.server = subprocess.Popen(
            [self.php, "-d", "memory_limit=512M", "-S", f"127.0.0.1:{self.port}",
             "-t", str(self.root / "public")],
            cwd=self.root, env=self.env, stdout=self.log_handle, stderr=subprocess.STDOUT)
        kg.wait_for("the web server", lambda: self.get("/v1/devices")[0], timeout=120)

    def get(self, path, token=None):
        """(status, body bytes) of one GET."""
        connection = http.client.HTTPConnection("127.0.0.1", self.port, timeout=120)
        try:
            headers = {"Accept": "application/json"}
            if token:
                headers["Authorization"] = f"Bearer {token}"
            connection.request("GET", path, headers=headers)
            response = connection.getresponse()
            return response.status, response.read()
        finally:
            connection.close()

    def stop(self):
        if self.server and self.server.poll() is None:
            self.server.terminate()
            try:
                self.server.wait(10)
            except subprocess.TimeoutExpired:
                self.server.kill()
                self.server.wait()
        if self.log_handle:
            self.log_handle.close()


class Daemon:
    """One kadupul-graphd with its own data, runtime and credentials."""

    # The most verbose level, so the acceptance secret scan covers it.
    log_level = "debug"

    def __init__(self, binary, directory, name="graphd", data_mode=0o700,
                 runtime_mode=0o700):
        self.binary = binary
        self.directory = pathlib.Path(directory)
        self.data = self.directory / "data"
        self.runtime = self.directory / "run"
        self.credentials = self.directory / "credentials"
        for path in (self.data, self.runtime, self.credentials, self.credentials / "gnmi"):
            kg.secret_dir(path)
        self.data.chmod(data_mode)
        self.runtime.chmod(runtime_mode)
        self.read_socket = self.runtime / "graphd.sock"
        self.admin_socket = self.runtime / "graphd-admin.sock"
        self.log_path = self.directory / f"{name}.log"
        self.config = self.directory / "graphd.toml"
        self.process = None
        uid = os.getuid()
        # JSON strings are valid TOML basic strings.
        self.config.write_text(
            f"data_dir = {json.dumps(str(self.data))}\n"
            f"runtime_dir = {json.dumps(str(self.runtime))}\n"
            f"credentials_dir = {json.dumps(str(self.credentials))}\n"
            f"providers_dir = {json.dumps(str(kg.GRAPHD / 'providers'))}\n"
            f"read_uids = [{uid}]\n"
            f"admin_uids = [{uid}]\n"
            f'[log]\nlevel = "{self.log_level}"\n')

    def credential(self, path, sim, ca):
        """A credential file that trusts `ca`, copied beside it."""
        copy = path.with_name(f"{path.stem}-ca.pem")
        kg.write_secret(copy, pathlib.Path(ca).read_text())
        self.write_credential(path, sim, str(copy.relative_to(self.credentials)))

    def write_credential(self, path, sim, ca_file):
        # ca_file is relative to credentials_dir; it may not leave it.
        kg.write_secret(path, (
            f"username = {json.dumps(kg.SIM_USERNAME)}\n"
            f"password = {json.dumps(sim.password)}\n"
            f"ca_file = {json.dumps(ca_file)}\n"))

    @property
    def sockets(self):
        return self.read_socket, self.admin_socket

    @property
    def environment(self):
        return {"KADUPUL_GRAPH_SOCKET": str(self.read_socket),
                "KADUPUL_GRAPH_ADMIN_SOCKET": str(self.admin_socket)}

    def start(self):
        with open(self.log_path, "a") as log:
            self.process = subprocess.Popen(
                [str(self.binary), "--config", str(self.config)],
                stdout=log, stderr=subprocess.STDOUT)

        def listening():
            if self.process.poll() is not None:
                raise AssertionError(
                    f"kadupul-graphd exited {self.process.returncode}: "
                    f"{self.log_path.read_text()[-2000:]}")
            # A socket file left by a killed daemon does not accept connections.
            for path in self.sockets:
                with socket.socket(socket.AF_UNIX) as probe:
                    probe.connect(str(path))
            return True

        kg.wait_for("the daemon's sockets", listening, timeout=60)

    def refuses_to_start(self):
        """(exit code or None, whether a socket answered) of one start."""
        with open(self.log_path, "a") as log:
            self.process = subprocess.Popen(
                [str(self.binary), "--config", str(self.config)],
                stdout=log, stderr=subprocess.STDOUT)
        answered = False
        deadline = time.monotonic() + 20
        while time.monotonic() < deadline and self.process.poll() is None and not answered:
            try:
                with socket.socket(socket.AF_UNIX) as probe:
                    probe.connect(str(self.read_socket))
                answered = True
            except OSError:
                time.sleep(0.2)
        code = self.process.poll()
        self.stop()
        return code, answered

    def kill(self):
        """SIGKILL: no chance to flush or clean up."""
        if self.process and self.process.poll() is None:
            self.process.kill()
            self.process.wait()

    def stop(self):
        if self.process and self.process.poll() is None:
            self.process.terminate()
            try:
                self.process.wait(20)
            except subprocess.TimeoutExpired:
                self.kill()


class _UnixConnection(http.client.HTTPConnection):
    def __init__(self, path):
        super().__init__("localhost", timeout=30)
        self.path = str(path)

    def connect(self):
        self.sock = socket.socket(socket.AF_UNIX)
        self.sock.settimeout(self.timeout)
        self.sock.connect(self.path)


def grpc_web_status(socket_path, method):
    """(gRPC status, answer bytes) of a call with an empty request, over gRPC-Web."""
    connection = _UnixConnection(socket_path)
    try:
        connection.request("POST", method, body=b"\x00\x00\x00\x00\x00", headers={
            "Content-Type": "application/grpc-web+proto",
            "Accept": "application/grpc-web+proto", "X-Grpc-Web": "1",
            "grpc-timeout": "10S"})
        response = connection.getresponse()
        body = response.read()
        status = response.getheader("grpc-status")
        answer = b"".join(f"{k}: {v}\n".encode() for k, v in response.getheaders()) + body
    finally:
        connection.close()
    while len(body) >= 5:
        length = int.from_bytes(body[1:5], "big")
        if body[0] & 0x80:
            found = re.search(rb"grpc-status:\s*(\d+)", body[5:5 + length], re.IGNORECASE)
            if found:
                status = found.group(1).decode()
        body = body[5 + length:]
    if status is None:
        raise RuntimeError(f"no grpc-status (HTTP {response.status})")
    return int(status), answer
