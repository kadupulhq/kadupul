# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later
"""Phase 1 steps added after the first review round.

Each is written from docs/graph/contracts.md, not from the code it checks.
The methods are mixed into the acceptance run.
"""

import sqlite3
import urllib.parse

import kgassert as a
import kgcommon as kg
import kgstack
from kgrun import HERE, LIST_PATH

EDGE_SCENARIO = HERE / "scenarios/edge.json"


def lifecycle(resource):
    return a.bare(resource.get("lifecycle"), "LIFECYCLE_")


class ReviewSteps:
    """Needs the daemon and the PHP module; see Stack for the helpers."""

    def source_status(self, name, env=None):
        reply = self.app.console_json(
            "kadupul:graph:source:status", name, "--json", env=env)
        return reply.get("status", reply)

    def poll(self, what, fetch, wanted, timeout=60, interval=0.5):
        """The first answer that satisfies the assertion, or the last one seen."""
        last = [None]

        def probe():
            last[0] = fetch()
            return wanted(last[0])[0]

        try:
            kg.wait_for(what, probe, timeout=timeout, interval=interval)
        except TimeoutError:
            pass  # the caller's assertion reports what was seen instead
        return last[0] if last[0] is not None else fetch()

    def graph_status(self):
        return self.app.console_json("kadupul:graph:status", "--json")

    # S3: the daemon opens no network listener.

    def listeners(self):
        self.check("P1-SEC-NET", "the socket list sees the simulator's listener (control)",
                   a.sockets(kg.listening_sockets(self.sim.process.pid), 1))
        self.check("P1-SEC-NET", "the daemon holds no listening TCP socket and no UDP socket",
                   a.sockets(kg.listening_sockets(self.main.process.pid), 0))

    # Public API: every successful answer carries position and time selection.

    def metadata(self):
        first = self.ids["Ethernet1"]
        site = self.scopes["site-a"]
        path = urllib.parse.quote(self.expected["interfaces"]["Ethernet1"]["path"], safe="")
        for label, route in (
                ("resource list", LIST_PATH),
                ("resource read", f"/v1/graph/resources/{first}"),
                ("resolve", f"/v1/graph/resources:resolve?path={path}"),
                ("scope list", "/v1/graph/scopes"),
                ("scope read", f"/v1/graph/scopes/{site}"),
                ("resource type list", "/v1/graph/resourceTypes")):
            self.check("P1-META", f"{label} carries the read position and time selection",
                       a.read_metadata(*self.get("operator-a", route)))
        self.check("P1-READ", "the scope read of site-a is complete and names no parent",
                   a.scope_is(*self.get("operator-a", f"/v1/graph/scopes/{site}"),
                              site, "site-a", "site", "site-a"))

    # Advertised support is recorded, and is only a claim.

    def advertised(self, when="while running"):
        wanted = self.expected["advertisedModels"]
        status = self.poll(
            "the advertised models", lambda: self.source_status("sw1"),
            lambda got: a.advertised_models(got, wanted), timeout=30)
        self.check("P1-ADVERT", f"source status lists the advertised models {when}",
                   a.advertised_models(status, wanted))
        self.check("P1-ADVERT", f"nothing read from the graph names the unused model {when}",
                   a.names_absent(self.bodies, [self.expected["unusedModel"]]))

    # Values at the edge: a second target with its own scope.

    def edge(self):
        wanted = self.expected["edge"]
        self.edge_sim = kg.Sim(self.sim_binary, EDGE_SCENARIO, self.work / "edge-sim")
        self.cleanups.append(self.edge_sim.stop)
        self.main.credential(self.main.credentials / "gnmi/edge.toml",
                             self.edge_sim, self.edge_sim.ca)
        parent = self.scope("edge-parent")
        scope = self.scope("edge", parent)
        self.upsert("edge", "file:gnmi/edge.toml", scope, target="edge", sim=self.edge_sim)
        for user in ("operator-e", "operator-f"):
            self.account(user)
            self.grant(user, parent)
        self.app.console("kadupul:graph:grant:add", "--user=operator-f",
                         f"--scope={scope}", "--deny", "--json")

        found = self.poll(
            "the three edge interfaces", lambda: self.interfaces("operator-e"),
            lambda got: a.equal(sorted(wanted["interfaces"]), sorted(got)), timeout=60)
        self.check("P1-EDGE", "a first snapshot with an unknown enumeration member is ingested",
                   a.equal(sorted(wanted["interfaces"]), sorted(found)))
        self.edge_ids = {name: a.resource_id(found[name]) for name in sorted(found)}
        self.edge_values("before the kill")
        self.unmodeled_status("after the first snapshot", 1)
        self.edge_access()
        self.unmodeled_changes()

    def edge_values(self, when):
        for name, properties in self.expected["edge"]["interfaces"].items():
            identifier = self.edge_ids.get(name)
            got = self.resource(identifier, "operator-e") if identifier else {}
            for prop in properties:
                # Ethernet2's oper-status is changed on purpose before the kill.
                if name == "Ethernet2" and prop["name"] == "oper-status" \
                        and when != "before the kill":
                    prop = self.expected["edge"]["becomesValid"]["property"]
                self.check("P1-EDGE", f"{when}, {name} {prop['name']} is exact",
                           a.property_is(got, prop))

    def unmodeled_status(self, when, count):
        status = self.poll(
            f"{count} unmodeled properties", lambda: self.source_status("edge"),
            lambda got: a.unmodeled_count(got, count), timeout=30)
        self.check("P1-UNMODELED", f"{when}, the source counts {count} unmodeled",
                   a.unmodeled_count(status, count))
        self.check("P1-UNMODELED", f"{when}, the source stays LIVE",
                   a.equal("LIVE", a.bare(str(status.get("phase", "")).upper(), "PHASE_")))
        if count:
            self.check("P1-UNMODELED", f"{when}, the status names type and property, not value",
                       a.refusal_names(status,
                                       ["openconfig.interfaces/Interface", "oper-status"],
                                       self.expected["edge"]["unmodeledValue"]))

    def edge_access(self):
        first = self.edge_ids.get("Ethernet1")
        absent = self.get("operator-f", f"/v1/graph/resources/{self.absent_id()}")
        if first:
            status, _ = self.get("operator-e", f"/v1/graph/resources/{first}")
            self.check("P1-DENY", "the inherited allow alone shows the resource (control)",
                       a.equal(200, status))
            self.check("P1-DENY", "a deny beats the inherited allow",
                       a.hidden_like_absent(
                           self.get("operator-f", f"/v1/graph/resources/{first}"), absent))
        self.check("P1-DENY", "the denied account lists nothing",
                   a.empty_list(*self.get("operator-f", LIST_PATH)))

        self.db.script("template", "graphnorealm")
        self.account("operator-n", template="graphnorealm")
        status, _ = self.get("operator-n", "/v1/openapi.json")
        self.check("P1-AUTHZ", "the account without the graph realm has a good token (control)",
                   a.equal(200, status))
        some = first or self.absent_id()
        for route in (LIST_PATH, f"/v1/graph/resources/{some}", "/v1/graph/scopes",
                      "/v1/graph/resourceTypes"):
            self.check("P1-AUTHZ", f"without the graph realm {route.split('?')[0]} is refused",
                       a.error_status(*self.get("operator-n", route),
                                      403, "PERMISSION_DENIED"))

    def unmodeled_changes(self):
        identifier = self.edge_ids.get("Ethernet2")
        if not identifier:
            self.check("P1-UNMODELED", "Ethernet2 exists to be changed",
                       a.truthy(False, "Ethernet2", sorted(self.edge_ids)))
            return
        others = [p for p in self.expected["edge"]["interfaces"]["Ethernet2"]
                  if p["name"] != "oper-status"]
        for step, count in (("becomesUnmodeled", 2), ("becomesValid", 1)):
            change = self.expected["edge"][step]
            before = self.resource(identifier, "operator-e")
            self.edge_sim.command(**change["command"])
            after = self.poll(
                step, lambda: self.resource(identifier, "operator-e"),
                lambda got, c=change: a.property_is(got, c["property"]), timeout=30)
            self.check("P1-UNMODELED", f"{step}: oper-status of Ethernet2",
                       a.property_is(after, change["property"]))
            self.check("P1-REV", f"{step}: the revision is newer",
                       a.newer_revision(before, after))
            for prop in others:
                self.check("P1-UNMODELED", f"{step}: {prop['name']} is untouched",
                           a.property_is(after, prop))
            self.unmodeled_status(step, count)

    def unmodeled_value_is_nowhere(self):
        blobs = [*self.bodies, *self.app.outputs,
                 ("main/graphd.log", self.main.log_path.read_bytes())]
        self.check("P1-UNMODELED", "no log, answer or command output holds the refused value",
                   a.contains_none(blobs, [self.expected["edge"]["unmodeledValue"]]))

    # A delete of a leaf never creates an interface or revives a deleted one.

    def late_deletes(self):
        late = self.expected["lateDeletes"]
        gone = self.ids[self.expected["changes"]["deleteInterface"]["interface"]]
        count = self.graph_status().get("resourceCount")
        self.sim.command(**late["deletedInterface"])
        self.sim.command(**late["neverReported"])
        # A later change on the same stream shows that both were processed.
        canary = late["canary"]
        self.sim.command(**canary["command"])
        after = self.await_property(self.ids[canary["interface"]], canary["property"])
        self.check("P1-LIFE", "a change sent after the late deletes is served",
                   a.property_is(after, canary["property"]))
        self.check("P1-LIFE", "a leaf delete leaves a deleted interface DELETED",
                   a.equal("DELETED", lifecycle(self.resource(gone))))
        self.check("P1-LIFE", "the list still holds only Ethernet1",
                   a.equal(["Ethernet1"], sorted(self.interfaces())))
        path = f"site-a:nodes/sw1/interfaces/{late['neverReportedName']}"
        status, body = self.get(
            "operator-a", f"/v1/graph/resources:resolve?path={urllib.parse.quote(path, safe='')}")
        self.check("P1-LIFE", "a leaf delete for an interface never reported creates nothing",
                   a.error_status(status, body, 404, "NOT_FOUND"))
        self.check("P1-LIFE", "the store holds no more resources than before",
                   a.equal(count, self.graph_status().get("resourceCount")))

    # While the store cannot commit, reads work and the change is kept.

    def store_lock(self):
        wanted = self.expected["storeLock"]
        identifier = self.ids[wanted["interface"]]
        before = self.resource(identifier)
        offset = self.main.log_path.stat().st_size
        holder = sqlite3.connect(self.main.data / "graph.sqlite3",
                                 timeout=30, isolation_level=None)
        try:
            holder.execute("BEGIN IMMEDIATE")
            self.sim.command(**wanted["command"])
            status = self.poll(
                "the store to be reported not writable", self.graph_status,
                lambda got: a.store_writable(got, False), timeout=60, interval=1)
            self.check("P1-STORE", "status reports the store not writable, with a class",
                       a.store_writable(status, False))
            self.check("P1-STORE", "the daemon logged a warning about the store",
                       a.warned(self.main.log_path.read_bytes()[offset:]))
            code, _ = self.get("operator-a", LIST_PATH)
            self.check("P1-STORE", "reads work while the lock is held", a.equal(200, code))
            self.check("P1-STORE", "nothing is reported as applied",
                       a.equal(a.revision(before), a.revision(self.resource(identifier))))
        finally:
            holder.close()  # closing rolls back and releases the write lock
        after = self.await_property(identifier, wanted["property"])
        self.check("P1-STORE", "the change made during the lock is applied after it",
                   a.property_is(after, wanted["property"]))
        status = self.poll(
            "the store to be reported writable", self.graph_status,
            lambda got: a.store_writable(got, True), timeout=60, interval=1)
        self.check("P1-STORE", "status recovers", a.store_writable(status, True))

    # The daemon does not start with directories others can reach.

    def startup_refusals(self):
        def daemon(label, **modes):
            made = kgstack.Daemon(self.daemon_binary, self.work / label, "graphd", **modes)
            self.cleanups.append(made.stop)
            return made

        for label, modes, what in (
                ("start-dg", {"data_mode": 0o750}, "a group-readable data_dir"),
                ("start-do", {"data_mode": 0o701}, "a data_dir others can enter"),
                ("start-ro", {"runtime_mode": 0o705}, "a runtime_dir open to others")):
            self.check("P1-SEC-DIR", f"the daemon refuses to start with {what}",
                       a.refused_start(*daemon(label, **modes).refuses_to_start()))
        control = daemon("start-ok", runtime_mode=0o750)
        control.start()
        self.check("P1-SEC-DIR", "a group-accessible runtime_dir is allowed (control)",
                   a.truthy(control.process.poll() is None, "running",
                            control.process.poll()))
        control.stop()

    # Setting names are fixed, and a target with resources keeps its identity.

    def upsert_rules(self):
        scope = self.scopes["site-a"]
        dummy = kg.new_secret()
        for name in ("community", "passphrase", "api_key", "credential", "pwd"):
            done = self.upsert(f"setting-{name.replace('_', '-')}", "file:gnmi/sw1.toml",
                               scope, check=False, settings=[f"{name}={dummy}"])
            self.check("P1-SEC-SET", f"a setting named {name} is refused",
                       a.refused_because(done.returncode, done.stdout + done.stderr,
                                         ["INVALID_ARGUMENT"], name))
            self.check("P1-SEC-SET", f"the refusal of {name} does not echo the value",
                       a.contains_none(
                           [("output", (done.stdout + done.stderr).encode())], [dummy]))
        done = self.upsert("sw1", "file:gnmi/sw1.toml", scope, target="sw9", check=False)
        self.check("P1-SEC-SET", "the target of a source with resources cannot change",
                   a.refused_because(done.returncode, done.stdout + done.stderr,
                                     ["INVALID_ARGUMENT", "FAILED_PRECONDITION"], "target"))

    def admin_answers(self, method, socket_path):
        status, answer = kgstack.grpc_web_status(socket_path, method)
        self.app.outputs.append((f"answer to {method}", answer))
        return status
