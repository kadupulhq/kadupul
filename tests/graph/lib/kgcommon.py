# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later
"""Helpers shared by the Kadupul Graph scripts. Standard library only."""

import json
import os
import pathlib
import secrets
import shutil
import socket
import subprocess
import tempfile
import time

ROOT = pathlib.Path(__file__).resolve().parents[3]
GRAPHD = ROOT / "graphd"
TARGET = pathlib.Path(os.environ.get("CARGO_TARGET_DIR", GRAPHD / "target"))
SIM_USERNAME = "collector"


def run(argv, *, timeout=600, env=None, cwd=None, stdin=None, check=True):
    """Runs a command. Secrets travel in env or stdin, never in argv."""
    done = subprocess.run(
        [str(a) for a in argv], capture_output=True, text=True, timeout=timeout,
        env=env, cwd=cwd, input=stdin, check=False)
    if check and done.returncode != 0:
        raise RuntimeError(
            f"{' '.join(str(a) for a in argv[:4])} ... exited {done.returncode}: "
            f"{(done.stderr or done.stdout)[-2000:]}")
    return done


def pinned(*argv):
    """A command run with the mise-pinned tools, or from PATH where CI has
    installed them itself (KADUPUL_GRAPH_ACCEPT_PHP is set)."""
    if os.environ.get("KADUPUL_GRAPH_ACCEPT_PHP"):
        return list(argv)
    return ["mise", "exec", "--", *argv]


def cargo_build(package):
    """Builds one release binary from the locked workspace and returns its path."""
    run(pinned("cargo", "build", "--release", "--locked", "-p", package),
        cwd=GRAPHD, timeout=1800)
    return TARGET / "release" / package


def run_dir(prefix):
    # Unix socket paths are limited to about 100 bytes, so the default is not
    # the long per-user temporary directory of macOS.
    base = os.environ.get("KADUPUL_GRAPH_ACCEPT_TMPDIR", "/tmp")
    return pathlib.Path(tempfile.mkdtemp(prefix=prefix, dir=base))


def write_secret(path, text):
    path.parent.mkdir(parents=True, exist_ok=True)
    fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
    with os.fdopen(fd, "w") as handle:
        handle.write(text)


def secret_dir(path):
    """A directory only its owner can enter, whatever the umask is."""
    path = pathlib.Path(path)
    path.mkdir(parents=True, exist_ok=True)
    path.chmod(0o700)
    return path


def process_environment(pid):
    """The environment of a running process of this user, as NAME=value text."""
    proc = pathlib.Path(f"/proc/{pid}/environ")
    if proc.parent.parent.is_dir():
        return proc.read_bytes().replace(b"\0", b"\n").decode(errors="replace")
    # macOS has no /proc: ps appends the environment to the command line.
    return run(["ps", "eww", "-o", "command=", "-p", str(pid)]).stdout


def _proc_listening_sockets(pid):
    inodes = set()
    for entry in pathlib.Path(f"/proc/{pid}/fd").iterdir():
        try:
            target = os.readlink(entry)
        except FileNotFoundError:  # closed since the directory was read
            continue
        if target.startswith("socket:["):
            inodes.add(target[8:-1])
    found = []
    for table in ("tcp", "tcp6", "udp", "udp6"):
        path = pathlib.Path(f"/proc/{pid}/net/{table}")
        if not path.exists():
            continue
        for line in path.read_text().splitlines()[1:]:
            fields = line.split()
            # 0A is LISTEN. Every UDP socket can receive, so each counts.
            if fields[9] in inodes and (table.startswith("udp") or fields[3] == "0A"):
                found.append(f"{table} {fields[1]}")
    return found


def listening_sockets(pid):
    """TCP sockets in LISTEN and every UDP socket that the process holds."""
    if pathlib.Path(f"/proc/{pid}/fd").is_dir():
        return _proc_listening_sockets(pid)
    done = run(["lsof", "-nP", "-a", "-p", str(pid), "-i"], check=False)
    # lsof exits 1 both for "nothing found" and for a failure that says why.
    if done.returncode not in (0, 1) or (done.returncode == 1 and done.stderr.strip()):
        raise RuntimeError(f"lsof exited {done.returncode}: {done.stderr[-500:]}")
    found = []
    for line in done.stdout.splitlines()[1:]:
        fields = line.split()
        if "UDP" in fields:
            found.append(f"udp {fields[-1]}")
        elif line.rstrip().endswith("(LISTEN)"):
            found.append(f"tcp {fields[-2]}")
    return found


def new_secret():
    return secrets.token_hex(24)


def free_port():
    with socket.socket() as listener:
        listener.bind(("127.0.0.1", 0))
        return listener.getsockname()[1]


def wait_for(what, probe, timeout=60, interval=0.25):
    """Polls probe until it returns something truthy."""
    deadline = time.monotonic() + timeout
    last = None
    while time.monotonic() < deadline:
        try:
            value = probe()
            if value:
                return value
        except (OSError, ValueError, RuntimeError) as error:
            last = error
        time.sleep(interval)
    detail = f": {last}" if last else ""
    raise TimeoutError(f"timed out after {timeout}s waiting for {what}{detail}")


class Sim:
    """A running kadupul-gnmi-sim and its control channel."""

    def __init__(self, binary, scenario, directory, sans=()):
        self.directory = pathlib.Path(directory)
        secret_dir(self.directory)
        self.password = new_secret()
        self.password_file = self.directory / "password"
        write_secret(self.password_file, self.password)
        argv = [binary, "--scenario", scenario, "--state-dir", self.directory,
                "--username", SIM_USERNAME, "--password-file", self.password_file]
        for name in sans:
            argv += ["--san", name]
        self.log = open(self.directory / "sim.log", "w")
        self.process = subprocess.Popen(
            [str(a) for a in argv], stdout=self.log, stderr=subprocess.STDOUT)
        ready = self.directory / "ready.json"

        def probe():
            if self.process.poll() is not None:
                raise AssertionError(
                    f"simulator exited: {(self.directory / 'sim.log').read_text()}")
            return ready.exists() and json.loads(ready.read_text())

        info = wait_for("the simulator", probe, timeout=30)
        self.address = info["address"]
        self.port = int(self.address.rsplit(":", 1)[1])
        self.control_path = info["control"]
        self.ca = self.directory / "ca.pem"
        self.other_ca = self.directory / "other-ca.pem"

    def command(self, **command):
        with socket.socket(socket.AF_UNIX) as client:
            client.settimeout(10)
            client.connect(self.control_path)
            client.sendall(json.dumps(command).encode() + b"\n")
            reply = json.loads(client.makefile().readline())
        if not reply.get("ok"):
            raise RuntimeError(
                f"simulator refused {command.get('cmd')}: {reply.get('error')}")
        return reply

    def stats(self):
        return self.command(cmd="stats")["stats"]

    def stop(self):
        if self.process.poll() is None:
            self.process.terminate()
            try:
                self.process.wait(5)
            except subprocess.TimeoutExpired:
                self.process.kill()
                self.process.wait()
        self.log.close()


def remove_tree(path):
    """Removes a run directory this process created."""
    shutil.rmtree(path, ignore_errors=True)
