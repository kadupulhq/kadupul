# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later
"""The acceptance assertions, as pure functions of what the system answered.

Each returns (ok, expected, actual), so that `--self-test` can hand them
deliberately wrong input and require them to fail.

Expected values come from the contract (docs/graph/contracts.md) and the
scenario. Where the contract leaves the JSON shape open, the readings below
accept more than one spelling of a name, never more than one value.
"""

import datetime
import json
import re

ID = r"[0-9a-hjkmnp-tv-z]{26}"


class Recorder:
    """Collects assertion results and prints one line for each."""

    def __init__(self):
        self.results = []

    def check(self, requirement, description, outcome):
        ok, expected, actual = outcome
        self.results.append({
            "id": requirement, "description": description,
            "status": "pass" if ok else "fail",
            "expected": expected, "actual": actual,
        })
        line = f"{'PASS' if ok else 'FAIL'} [{requirement}] {description}"
        if not ok:
            line += (f"\n     expected: {json.dumps(expected, default=str)}"
                     f"\n     actual:   {json.dumps(actual, default=str)}")
        print(line, flush=True)
        return ok

    @property
    def failed(self):
        return [r for r in self.results if r["status"] == "fail"]


def equal(expected, actual):
    # type() too: True == 1 and "9000" != 9000 must both be told apart.
    return (type(expected) is type(actual) and expected == actual), expected, actual


def truthy(condition, expected, actual):
    return bool(condition), expected, actual


def find_id(text, prefix):
    """The identifier with this prefix in "kr_..." or "resources/kr_..."."""
    found = re.search(rf"(?:^|/)({prefix}_{ID})$", str(text or ""))
    return found.group(1) if found else None


def resource_id(resource):
    return find_id(resource.get("id"), "kr") or find_id(resource.get("name"), "kr")


def parent_id(resource):
    return find_id(resource.get("parent") or resource.get("parentId"), "kr")


def bare(value, prefix):
    """"FACET_OBSERVED_STATE" and "OBSERVED_STATE" name the same thing."""
    return value.removeprefix(prefix) if isinstance(value, str) else value


def plain(value):
    """A value, whether sent bare or as {"uintValue": "9000"}."""
    if isinstance(value, dict) and len(value) == 1:
        key, inner = next(iter(value.items()))
        if key.endswith("Value"):
            return inner
    return value


def properties(resource):
    """Properties by (name, facet), from a list or from a map by name."""
    items = resource.get("properties") or []
    if isinstance(items, dict):
        items = [dict(entry, name=name)
                 for name, entries in items.items()
                 for entry in (entries if isinstance(entries, list) else [entries])]
    found = {}
    for item in items:
        key = (item.get("name"), bare(item.get("facet"), "FACET_"))
        # Two entries for one key would hide one of them.
        found[key] = dict(item, _duplicate=True) if key in found else item
    return found


def property_is(resource, expected):
    item = properties(resource).get((expected["name"], expected["facet"]))
    if item is None:
        return False, expected, None
    actual = {"name": item.get("name"), "facet": bare(item.get("facet"), "FACET_"),
              "state": bare(item.get("state"), "PROPERTY_STATE_")}
    value = plain(item.get("value"))
    if value is not None:
        actual["value"] = value
    ok = (actual == expected and not item.get("_duplicate")
          and type(actual.get("value")) is type(expected.get("value")))
    return ok, expected, actual


def no_property_named(resource, names):
    present = sorted({name for name, _ in properties(resource) if name in names})
    return not present, [], present


def parse_time(text):
    """RFC 3339 UTC to nanoseconds since the epoch."""
    found = re.fullmatch(r"(\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d)(?:\.(\d{1,9}))?(?:Z|\+00:00)",
                         text or "")
    if not found:
        return None
    base = datetime.datetime.fromisoformat(found.group(1)).replace(tzinfo=datetime.UTC)
    return int(base.timestamp()) * 10**9 + int((found.group(2) or "").ljust(9, "0"))


def effective_time_is(resource, expected_property, expected_time):
    item = properties(resource).get(
        (expected_property["name"], expected_property["facet"])) or {}
    actual = (item.get("effectiveTime") or item.get("effectiveFrom")
              or item.get("effectiveFromTime"))
    ok = actual is not None and parse_time(actual) == parse_time(expected_time)
    return ok, expected_time, actual


def revision(resource):
    try:
        return int(resource.get("revision"))
    except (TypeError, ValueError):
        return None


def newer_revision(before, after):
    first, second = revision(before), revision(after)
    ok = first is not None and second is not None and second > first
    return ok, f"greater than {first}", second


def position(body):
    metadata = body.get("readMetadata") or body.get("metadata") or {}
    try:
        return int(metadata.get("position"))
    except (TypeError, ValueError):
        return None


def error_status(status, body, http, code):
    try:
        actual = json.loads(body)["error"]["status"]
    except (ValueError, KeyError, TypeError):
        actual = None
    return (status == http and actual == code), [http, code], [status, actual]


def hidden_like_absent(hidden, absent):
    """Two (status, body bytes) answers that must not be distinguishable."""
    ok = (hidden[0] == 404 and absent[0] == 404 and hidden[1] == absent[1]
          and error_status(*hidden, 404, "NOT_FOUND")[0])
    return (ok, [absent[0], absent[1].decode(errors="replace")],
            [hidden[0], hidden[1].decode(errors="replace")])


def empty_list(status, body):
    try:
        parsed = json.loads(body)
        items, token = parsed["resources"], parsed.get("nextPageToken") or ""
    except (ValueError, KeyError, TypeError):
        items, token = None, None
    ok = status == 200 and items == [] and token == ""
    return ok, [200, [], ""], [status, items, token]


def contains_none(blobs, secrets):
    """blobs: (label, bytes). Reports labels only, never a secret."""
    found = sorted({label for label, data in blobs
                    for secret in secrets if secret.encode() in data})
    return not found, [], found


def names_absent(blobs, names):
    """No response holds any of the names, in any letter case."""
    found = sorted({f"{name} in {label}" for label, data in blobs for name in names
                    if name.lower().encode() in data.lower()})
    # No responses at all would hold no names either.
    return bool(blobs) and not found, [], found if blobs else "no responses"


def same_empty_list(field, hidden, absent):
    """Two (status, body) list answers: both empty and otherwise alike.

    The read position counts commits in the whole store and effectiveTime is
    the moment of the request, so neither can match between two reads.
    """
    def parsed(answer):
        try:
            body = json.loads(answer[1])
            for field_name in ("position", "effectiveTime"):
                body.get("readMetadata", {}).pop(field_name, None)
        except (ValueError, AttributeError):
            body = None
        return [answer[0], body]

    first, second = parsed(hidden), parsed(absent)
    ok = (first == second and first[0] == 200 and first[1] is not None
          and first[1].get(field) == [] and not first[1].get("nextPageToken"))
    return ok, second, first


def token_refused(status, body):
    """A stale page token is a client error, and no page comes with it."""
    try:
        parsed = json.loads(body)
        code = parsed["error"]["status"]
    except (ValueError, KeyError, TypeError):
        parsed, code = {}, None
    ok = (status == 400 and code in ("INVALID_ARGUMENT", "FAILED_PRECONDITION")
          and "resources" not in parsed)
    return ok, [400, "INVALID_ARGUMENT", "no resources"], [status, code]


def socket_mode(mode):
    return mode == 0o660, "0o660", oct(mode)
