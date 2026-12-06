#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Verify selected permanent deletes against disposable storage_matrix trash entries."""
import json
import os
import re
import sys
import time
import uuid
import xml.etree.ElementTree as ET
from pathlib import Path
from urllib.parse import quote, unquote, urlsplit

from storage_matrix import FIXTURE_MARKER, MOUNTS, USER, load_mounts


def inventory(fixture, mounts=MOUNTS):
    prefix = fixture.dav_prefix + f"trashbin/{quote(fixture.user, safe='')}/trash/"
    body = b"""<d:propfind xmlns:d="DAV:" xmlns:n="http://nextcloud.org/ns">
        <d:prop><n:trashbin-original-location/><n:trashbin-filename/>
        <n:trashbin-deletion-time/><d:resourcetype/></d:prop></d:propfind>"""
    data = fixture.request("PROPFIND", fixture.origin + prefix, [207], body,
                           {"Depth": "1", "Content-Type": "application/xml"})
    items = {}
    for row in ET.fromstring(data).findall("{DAV:}response"):
        location = row.findtext(".//{http://nextcloud.org/ns}trashbin-original-location", "").strip("/")
        match = re.fullmatch(r"(?:(?P<mount>[^/]+)/)?matrix-[0-9a-f]{32}/moved\.txt", location)
        if not match or (match["mount"] or "") not in mounts:
            continue
        when = int(row.findtext(".//{http://nextcloud.org/ns}trashbin-deletion-time", "0"))
        if when <= 0 or time.time() - when < 300:
            continue
        path = row.findtext("{DAV:}href", "").rstrip("/")
        leaf = unquote(path[len(prefix):])
        if (not path.startswith(prefix) or not leaf or leaf in (".", "..") or "/" in leaf or "\\" in leaf
                or urlsplit(path).netloc or urlsplit(path).query or urlsplit(path).fragment):
            raise ValueError("Unexpected DAV trash path in a candidate fixture")
        kind = "directory" if row.find(".//{DAV:}resourcetype/{DAV:}collection") is not None else "file"
        items.setdefault((match["mount"] or "", kind), []).append((when, path))
    return items


def read_fixture(fixture, path, kind):
    child = "/sub/sub/" + quote("a #%.txt") if kind == "directory" else ""
    data = fixture.request("GET", fixture.origin + path + child, [200])
    return len(data) == 193 and data.startswith(FIXTURE_MARKER)


def queue_delete(fixture, paths):
    entries = [{"source": path.split("/remote.php/dav/", 1)[1]} for path in paths]
    batch = fixture.api(payload={"requestId": str(uuid.uuid4()), "operation": "delete", "entries": entries})
    deadline = time.monotonic() + 600
    while any(entry["status"] in ("queued", "running") for entry in batch["entries"]):
        if time.monotonic() >= deadline:
            raise TimeoutError("Trash batch " + batch["id"])
        time.sleep(2)
        batch = fixture.api("/" + batch["id"])
    if len(batch["entries"]) != len(entries):
        raise ValueError("Partial trash batch response")
    if any(entry["status"] != "succeeded" for entry in batch["entries"]):
        raise RuntimeError([(entry["source"], entry["status"], entry.get("message")) for entry in batch["entries"]])
    return batch["id"]


def run(fixture, journal, dav_client=None, mounts=MOUNTS, check_only=False):
    """Only choose old test fixtures matching the original QA naming and bytes."""
    dav_client = dav_client or fixture
    completed = set()
    scope = {"server": fixture.base, "user": fixture.user, "format": 1}
    expected = {(m, k, v) for m in mounts for k in ("file", "directory") for v in ("dav", "server")}
    if journal.exists():
        for line in journal.read_text(encoding="utf-8").splitlines():
            row = json.loads(line)
            if row.get("scope") != scope:
                raise ValueError("Trash journal belongs to another server, account, or test format")
            if row["passed"] is True:
                completed.add((row["mount"], row["object"], row["mode"]))
    if check_only or expected <= completed:
        return expected - completed
    candidates = inventory(fixture, mounts)
    def absent(path):
        fixture.request("PROPFIND", fixture.origin + path, [404], headers={"Depth": "0"})
    with journal.open("a", buffering=1, encoding="utf-8") as output:
        def record(mount, kind, mode, batch=None):
            row = {"scope": scope, "mount": mount, "object": kind, "mode": mode, "passed": True}
            if batch:
                row["batch"] = batch
            print(json.dumps(row), file=output, flush=True)
            os.fsync(output.fileno())
            completed.add((mount, kind, mode))
        for mount in mounts:
            queued = []
            for kind in ("file", "directory"):
                key = mount, kind
                available = sorted(candidates.get(key, []))
                for mode in ("dav", "server"):
                    if (*key, mode) in completed:
                        continue
                    while available:
                        _, path = available.pop(0)
                        if read_fixture(fixture, path, kind):
                            break
                    else:
                        continue
                    if mode == "server":
                        queued.append((kind, path))
                        continue
                    dav_client.request("DELETE", fixture.origin + path, [204])
                    absent(path)
                    record(mount, kind, mode)
            if queued:
                batch_id = queue_delete(fixture, [path for _, path in queued])
                for kind, path in queued:
                    absent(path)
                    record(mount, kind, "server", batch_id)
    return expected - completed


if __name__ == "__main__":
    import argparse
    from storage_matrix import Fixture
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--base", required=True)
    parser.add_argument("--password-file", type=Path)
    parser.add_argument("--journal", type=Path, required=True)
    parser.add_argument("--mounts-json", type=Path)
    parser.add_argument("--user", default=USER)
    parser.add_argument("--check-only", action="store_true")
    args = parser.parse_args()
    if not args.check_only and not args.password_file:
        parser.error("A live run requires --password-file")
    mounts = load_mounts(args.mounts_json)
    password = "" if args.check_only else args.password_file.read_text().strip()
    missing = run(Fixture(args.base, password, args.user), args.journal, mounts=mounts, check_only=args.check_only)
    print(json.dumps({"expected": len(mounts) * 4, "missing": sorted(missing)}, ensure_ascii=False), file=sys.stderr)
    raise SystemExit(1 if missing else 0)
