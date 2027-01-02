# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later
"""Brings up the disposable stack, step by step, for the graph checks."""

import json
import os
import re
import stat
import sys
import time
import urllib.parse
import uuid

import kgassert as a
import kgcommon as kg
import kgstack

HERE = kg.ROOT / "tests/graph"
SCENARIO = HERE / "scenarios/phase1.json"
EXPECTED = HERE / "expected/phase1.json"
INTERFACE_TYPE = "openconfig.interfaces/Interface"
LIST_PATH = "/v1/graph/resources?type=" + urllib.parse.quote(INTERFACE_TYPE, safe="")


class Stack:
    """One run: database, application copy, accounts, simulator, daemon."""

    def __init__(self, expected, partial):
        self.expected = expected
        self.partial = partial
        self.record = a.Recorder()
        self.work = kg.run_dir("kg-accept-")
        self.cleanups = []
        self.bodies = []
        self.tokens = {}
        self.not_run = []
        self.versions = {}
        self.php = kgstack.tool("php")

    def check(self, requirement, description, outcome):
        return self.record.check(requirement, description, outcome)

    def get(self, who, path):
        status, body = self.app.get(path, self.tokens.get(who))
        self.bodies.append((f"response to {who or 'nobody'} for {path}", body))
        return status, body

    def get_json(self, who, path):
        status, body = self.get(who, path)
        if status != 200:
            raise RuntimeError(f"GET {path} as {who} answered {status}: {body[:300]!r}")
        return json.loads(body)

    def resource(self, identifier, who="operator-a"):
        body = self.get_json(who, f"/v1/graph/resources/{identifier}")
        return body.get("resource", body)

    def interfaces(self, who="operator-a"):
        listed = self.get_json(who, LIST_PATH)
        return {r.get("displayName"): r for r in listed["resources"]}

    def build(self):
        self.sim_binary = kg.cargo_build("kadupul-gnmi-sim")
        self.daemon_binary = None if self.partial else kg.cargo_build("kadupul-graphd")
        self.versions.update({
            "rustc": kg.run(kg.pinned("rustc", "-V"), cwd=kg.GRAPHD).stdout.strip(),
            "php": kg.run([self.php, "-r", "echo PHP_VERSION;"]).stdout,
            "python": sys.version.split()[0],
        })
        self.check("P1-BUILD", "release binaries are built",
                   a.truthy(self.sim_binary.exists(), "built", str(self.sim_binary)))

    def database(self):
        self.db = kgstack.Database(self.work, self.php)
        self.cleanups.append(self.db.stop)
        self.db.wait()
        self.db.load()
        self.check("P1-DB", "cacti.sql is loaded into a disposable database",
                   a.truthy(self.db.script("user-id", "admin"), "an admin account", None))

    def application(self):
        self.main = kgstack.Daemon(self.daemon_binary, self.work / "main")
        self.cleanups.append(self.main.stop)
        self.app = kgstack.Application(self.work, self.db, self.php, self.main.sockets)
        self.cleanups.append(self.app.stop)

    def realm(self):
        named = os.environ.get("KADUPUL_GRAPH_ACCEPT_REALM") or self.expected["graphReadRealm"]
        if named:
            return int(named)
        arrays = (self.app.root / "include/global_arrays.php").read_text()
        found = re.findall(
            r"(\d+)\s*=>\s*__\('[^']*(?:Kadupul Graph|Graph Resources|Graph Read)[^']*'\)",
            arrays)
        if len(set(found)) == 1:
            return int(found[0])
        if self.partial:
            return None
        raise RuntimeError(
            "cannot tell which realm grants graph reads: set KADUPUL_GRAPH_ACCEPT_REALM")

    def accounts(self, names=("operator-a", "operator-b")):
        realm = self.realm()
        if realm is None:
            self.not_run.append("grant the graph-read realm (no such realm in this checkout)")
        # Only the graph realm: an administrator could hide a scope failure.
        self.db.script("template", "graphtemplate", *([str(realm)] if realm else []))
        for name in names:
            self.account(name)

    def account(self, name, template="graphtemplate"):
        self.app.console("kadupul:user:copy", template, name)
        self.db.script("activate", name)
        user = self.db.script("user-id", name)
        token = self.app.console(
            "kadupul:user:api-token-create", user, "acceptance", "--days=1").stdout.strip()
        self.tokens[name] = token
        self.check("P1-ACCT", f"{name} has an account and an API token",
                   a.truthy(token.startswith("kadupul_"), "a kadupul_ token",
                            f"{len(token)} characters"))

    def simulator(self):
        self.sim = kg.Sim(self.sim_binary, SCENARIO, self.work / "sim")
        self.cleanups.append(self.sim.stop)
        self.main.credential(self.main.credentials / "gnmi/sw1.toml", self.sim, self.sim.ca)
        self.check("P1-SIM", "the simulator is listening with run-time TLS material",
                   a.truthy(self.sim.ca.exists() and self.sim.other_ca.exists(),
                            "ca.pem and other-ca.pem", self.sim.address))

    def web(self):
        self.app.serve()
        # The description needs a valid token and no realm.
        # A PHP timeout can answer 200 with an error page, so the body must parse.
        self.check("P1-WEB", "the API answers an authenticated request with its description",
                   a.openapi(*self.get("operator-a", "/v1/openapi.json")))
        self.check("P1-SEC-WEB", "the web server process has the read socket and not the"
                   " administrative one", a.environment(
                       kg.process_environment(self.app.server.pid),
                       ["KADUPUL_GRAPH_SOCKET"], ["KADUPUL_GRAPH_ADMIN_SOCKET"]))
        self.check("P1-AUTHN", "a request without a token is refused",
                   a.error_status(*self.get(None, "/v1/devices"), 401, "UNAUTHENTICATED"))

    def start_daemon(self):
        self.main.start()
        for path in self.main.sockets:
            self.check("P1-SEC-MODE", f"{path.name} has mode 0660",
                       a.socket_mode(stat.S_IMODE(path.stat().st_mode)))

    def configure(self):
        status = self.app.console_json("kadupul:graph:status", "--json")
        self.root_scope = status.get("rootScopeId")
        self.check("P1-ADMIN", "kadupul:graph:status reports a ready daemon",
                   a.truthy(status.get("ready") is True, True, status))
        self.scopes = {}
        for name in ("site-a", "site-b"):
            created = self.app.console_json(
                "kadupul:graph:scope:create", f"--name={name}", "--kind=site", "--json")
            found = re.search(rf"ks_{a.ID}", json.dumps(created.get("scope", created)))
            self.check("P1-ADMIN", f"scope {name} is created",
                       a.truthy(found, "a ks_ identifier", created))
            self.scopes[name] = found.group(0)
        self.upsert("sw1", "file:gnmi/sw1.toml", self.scopes["site-a"])
        for user, scope in (("operator-a", "site-a"), ("operator-b", "site-b")):
            self.app.console("kadupul:graph:grant:add", f"--user={user}",
                             f"--scope={self.scopes[scope]}", "--json")

    def upsert(self, name, credential_ref, scope, env=None, check=True, target="sw1",
               sim=None, settings=()):
        extra = [part for setting in settings for part in ("--setting", setting)]
        return self.app.console(
            "kadupul:graph:source:upsert", f"--name={name}", "--connector=gnmi",
            f"--scope={scope}", f"--endpoint=127.0.0.1:{(sim or self.sim).port}",
            f"--credential-ref={credential_ref}", "--setting", f"target={target}",
            "--setting", f"node_name={target}", *extra, "--json", env=env, check=check)

    def absent_id(self, prefix="kr"):
        """A well-formed identifier that names nothing: a fresh UUIDv7."""
        value = int(time.time() * 1000) << 80 | 0x7 << 76 | 0x2 << 62 \
            | uuid.uuid4().int & ((0xFFF << 64) | (1 << 62) - 1)
        digits = "0123456789abcdefghjkmnpqrstvwxyz"
        return f"{prefix}_" + "".join(
            digits[value >> shift & 31] for shift in range(125, -1, -5))

    def close(self, keep):
        for cleanup in reversed(self.cleanups):
            try:
                cleanup()
            except Exception as error:
                print(f"cleanup failed: {error}", file=sys.stderr)
        if not keep:
            kg.remove_tree(self.work)
            return
        # Logs stay; files that hold a secret do not.
        for path in [*self.work.glob("*/password"), *self.work.glob("*/server.key"),
                     self.work / "app/include/config.php",
                     *self.work.glob("*/credentials/gnmi/*.toml"),
                     *self.work.glob("*/outside.toml")]:
            path.unlink(missing_ok=True)
        kg.remove_tree(self.work / "app/include/vendor")
        print(f"logs kept in {self.work}")
