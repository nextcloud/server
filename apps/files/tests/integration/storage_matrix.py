#!/usr/bin/env python3
# SPDX-FileCopyrightText: Nextcloud GmbH and Nextcloud contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Exercise ordinary DAV and the Nextcloud Files queue on disposable QA paths."""
import argparse
import base64
import json
import os
import sys
import time
import uuid
from concurrent.futures import ThreadPoolExecutor, as_completed
from io import BytesIO
from itertools import product
from pathlib import Path
from urllib.error import HTTPError
from urllib.parse import quote, urlsplit
from urllib.request import HTTPRedirectHandler, Request, build_opener
from zipfile import ZipFile


USER = "fileops-ext-qa"
MOUNTS = ["", "EXT-01 Local", "EXT-02-WebDAV-RW", "EXT-03-Garage",
          "EXT-04-SMB-RW", "EXT-05 SFTP", "EXT-05 SFTP Key", "EXT-06-Nextcloud",
          "EXT-07-FTP", "EXT-07-FTPS-via-Nextcloud", "EXT-08-Swift"]
STEPS = ["rename", "copy", "move", "delete"]
FIXTURE_MARKER = b"nextcloud-storage-matrix-v1:"


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


class UnconfirmedOperation(RuntimeError):
    """Keep the original fixture while the worker may still be using it."""


def load_mounts(path):
    mounts = json.loads(path.read_text(encoding="utf-8")) if path else MOUNTS
    if (not isinstance(mounts, list) or not mounts
            or any(not isinstance(m, str) or "/" in m or "\\" in m or m in (".", "..") for m in mounts)
            or len(set(mounts)) != len(mounts)):
        raise ValueError("Provide unique top-level DAV directory names. Use an empty name for home.")
    return mounts


def case_key(row):
    return tuple(row[k] for k in ("source", "target", "mode", "object"))


def check_journal(path, scope, expected):
    passed = set()
    if path and path.is_file():
        for line in path.read_text(encoding="utf-8").splitlines():
            row = json.loads(line)
            if row.get("scope") != scope:
                raise ValueError("Journal belongs to another server, account, or test format")
            if row.get("passed") == STEPS and not row.get("error") and not row.get("cleanup_errors"):
                passed.add(case_key(row))
    return passed.intersection(expected)


class Fixture:
    verify_tree_archive = False

    def __init__(self, base, password, user=USER):
        self.base = base.rstrip("/")
        server = urlsplit(self.base)
        if (server.scheme not in ("http", "https") or not server.hostname or server.username is not None
                or server.password is not None or server.query or server.fragment):
            raise ValueError("Provide the canonical HTTP(S) Nextcloud URL without credentials or a query")
        self.origin = f"{server.scheme}://{server.netloc}"
        self.dav_prefix = server.path + "/remote.php/dav/"
        self.opener = build_opener(NoRedirect)
        self.user = user
        self.dav = self.base + "/remote.php/dav/files/" + quote(user, safe="") + "/"
        self.ocs = self.base + "/ocs/v2.php/apps/files/api/v1/operation-batches"
        self.auth = "Basic " + base64.b64encode((user + ":" + password).encode()).decode()

    def request(self, method, url, expected, body=None, headers=None):
        req = Request(url, method=method, data=body, headers={
            "Authorization": self.auth, **(headers or {})})
        try:
            response = self.opener.open(req, timeout=90)
        except HTTPError as exc:
            response = exc
        with response:
            data = response.read()
            if response.status not in expected:
                raise RuntimeError(f"{method} {url} returned {response.status}, expected {expected}")
            return data

    def api(self, suffix="", payload=None):
        data = self.request("GET" if payload is None else "POST", self.ocs + suffix + "?format=json",
                            [200, 201, 202], None if payload is None else json.dumps(payload).encode(),
                            {"OCS-APIRequest": "true", "Content-Type": "application/json"})
        return json.loads(data)["ocs"]["data"]

    def operation(self, mode, action, source, target=None):
        if mode == "dav":
            headers = {"Destination": self.dav + quote(target), "Overwrite": "F"} if target else {}
            self.request(action.upper(), self.dav + quote(source), [201, 204], headers=headers)
            return
        root = "files/" + quote(self.user, safe="") + "/"
        entry = {"source": root + quote(source)}
        if target:
            entry["destination"] = root + quote(target)
        request_id = str(uuid.uuid4())
        batch_id = None
        try:
            batch = self.api(payload={"requestId": request_id, "operation": action, "entries": [entry]})
            batch_id = batch["id"]
            until = time.monotonic() + 600
            while batch["entries"][0]["status"] in ("queued", "running"):
                if time.monotonic() > until:
                    raise TimeoutError("The worker has not finished")
                time.sleep(1)
                batch = self.api("/" + batch_id)
        except Exception as exc:
            raise UnconfirmedOperation(f"{action} request {request_id}, batch {batch_id}: {exc}") from exc
        if batch["entries"][0]["status"] != "succeeded":
            raise RuntimeError(f"{action} {batch['id']}: {batch['entries'][0]}")

    def scenario(self, case, tree=False):
        source_mount, target_mount, mode = case
        name = "matrix-" + uuid.uuid4().hex
        src, dst = [(mount + "/" if mount else "") + name for mount in (source_mount, target_mount)]
        roots = []
        passed = []
        can_cleanup = True
        result = {"source": source_mount, "target": target_mount, "mode": mode,
                  "object": "directory" if tree else "file", "passed": passed}
        try:
            for path in dict.fromkeys((src, dst)):
                self.request("MKCOL", self.dav + quote(path), [201])
                roots.append(path)
            a, b = src + "/файл #%.txt", src + "/renamed.txt"
            c, d = dst + "/copy.txt", dst + "/moved.txt"
            data = FIXTURE_MARKER + os.urandom(193 - len(FIXTURE_MARKER))
            contents = {"": data}
            if tree:
                # The child with its parent's name must not disappear during enumeration.
                for subset in ("", "/sub", "/sub/sub", "/empty"):
                    self.request("MKCOL", self.dav + quote(a + subset), [201])
                contents = {"/sub/sub/a #%.txt": data, "/sub/b.txt": b"second", "/zero.txt": b""}
            for suffix, payload in contents.items():
                self.request("PUT", self.dav + quote(a + suffix), [201], payload, {"If-None-Match": "*"})
            def content(path):
                if tree and self.verify_tree_archive:
                    root = path.rsplit("/", 1)[-1]
                    archive = self.request("GET", self.dav + quote(path), [200],
                                           headers={"Accept": "application/zip"})
                    with ZipFile(BytesIO(archive)) as bundle:
                        names = bundle.namelist()
                        expected = {root + p for p in ("/", "/sub/", "/sub/sub/", "/empty/")}
                        expected.update(root + p for p in contents)
                        if len(names) != len(expected) or set(names) != expected:
                            raise ValueError("Directory tree mismatch at " + path)
                        for suffix, payload in contents.items():
                            if bundle.read(root + suffix) != payload:
                                raise ValueError("Content mismatch at " + path + suffix)
                    return
                for suffix, payload in contents.items():
                    if self.request("GET", self.dav + quote(path + suffix), [200]) != payload:
                        raise ValueError("Content mismatch at " + path + suffix)
                if tree:
                    self.request("PROPFIND", self.dav + quote(path + "/empty"), [207], headers={"Depth": "0"})
            def absent(path):
                self.request("PROPFIND", self.dav + quote(path), [404], headers={"Depth": "0"})
            self.operation(mode, "move", a, b)
            absent(a)
            content(b)
            passed.append("rename")
            self.operation(mode, "copy", b, c)
            content(c)
            content(b)
            passed.append("copy")
            self.operation(mode, "move", b, d)
            content(d)
            absent(b)
            passed.append("move")
            self.operation(mode, "delete", d)
            absent(d)
            passed.append("delete")
        except UnconfirmedOperation as exc:
            can_cleanup = False
            result.update(error=str(exc), retained_paths=list(roots))
        except Exception as exc:
            result["error"] = str(exc)
        finally:
            for path in roots if can_cleanup else []:
                try:
                    self.request("DELETE", self.dav + quote(path), [204, 404])
                except Exception as exc:
                    try:
                        self.request("PROPFIND", self.dav + quote(path), [404], headers={"Depth": "0"})
                    except Exception:
                        result.setdefault("cleanup_errors", []).append(str(exc))
                    else:
                        result.setdefault("cleanup_verified_absent", []).append(path)
        return result


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("--base", required=True)
    parser.add_argument("--password-file", type=Path)
    parser.add_argument("--user", default=USER, help="Account used exclusively for this test")
    parser.add_argument("--mode", choices=["dav", "server"])
    parser.add_argument("--workers", type=int, default=2)
    parser.add_argument("--tree", action="store_true")
    parser.add_argument("--archive", action="store_true",
                        help="Verify the complete tree and exact bytes from a DAV ZIP download")
    parser.add_argument("--full", action="store_true", help="Every ordered pair in both modes, for files and trees")
    parser.add_argument("--mounts-json", type=Path, help="JSON array of writable mount directory names")
    parser.add_argument("--journal", type=Path, help="Persist successful or failed attempts and resume missing cases")
    parser.add_argument("--check-only", action="store_true", help="Check completeness without sending any requests")
    parser.add_argument("--mount", help="Run the same-mount case for one configured test mount")
    parser.add_argument("--pair", nargs=2, action="append", metavar=("SOURCE", "TARGET"),
                        help="Test a specific mount pair; use an empty string for internal storage")
    args = parser.parse_args()
    if args.full and (args.mode or args.mount is not None or args.pair or args.tree):
        parser.error("--full already includes every mode, mount and object")
    if not args.full and not args.mode:
        parser.error("Choose --full or provide --mode")
    if args.mount is not None and args.pair or args.workers < 1:
        parser.error("Use a positive worker count and choose either --mount or --pair")
    if args.check_only and not args.journal or not args.check_only and not args.password_file:
        parser.error("--check-only requires --journal. A live run requires --password-file.")
    mounts = load_mounts(args.mounts_json)
    if args.full:
        expected = set(product(mounts, mounts, ("dav", "server"), ("file", "directory")))
    else:
        pairs = [(m, m) for m in mounts]
        if "" in mounts:
            pairs.extend((a, b) for m in mounts if m for a, b in [("", m), (m, "")])
        for a, b in [("EXT-03-Garage", "EXT-04-SMB-RW"), ("EXT-02-WebDAV-RW", "EXT-05 SFTP")]:
            if a in mounts and b in mounts:
                pairs.extend([(a, b), (b, a)])
        if args.mount is not None:
            pairs = [(args.mount, args.mount)]
        if args.pair:
            pairs = args.pair
        if any(m not in mounts for pair in pairs for m in pair):
            parser.error("An explicit pair is outside the configured mount inventory")
        expected = {(a, b, args.mode, "directory" if args.tree else "file") for a, b in pairs}
    scope = {"server": args.base.rstrip("/"), "user": args.user, "format": 1}
    passed = check_journal(args.journal, scope, expected)
    if not args.check_only:
        fixture = Fixture(args.base, args.password_file.read_text().strip(), args.user)
        fixture.verify_tree_archive = args.archive
        def verify(case):
            return fixture.scenario(case[:3], case[3] == "directory")
        with ThreadPoolExecutor(max_workers=args.workers) as pool:
            futures = [pool.submit(verify, case) for case in sorted(expected - passed)]
            for future in as_completed(futures):
                result = future.result()
                result["scope"] = scope
                line = json.dumps(result, ensure_ascii=False)
                if args.journal:
                    with args.journal.open("a", encoding="utf-8") as journal:
                        journal.write(line + "\n")
                        journal.flush()
                        os.fsync(journal.fileno())
                print(line, flush=True)
                if result.get("passed") == STEPS and not result.get("error") and not result.get("cleanup_errors"):
                    passed.add(case_key(result))
    missing = expected - passed
    print(json.dumps({"passed": len(passed), "expected": len(expected), "missing": sorted(missing)},
                     ensure_ascii=False), file=sys.stderr)
    raise SystemExit(1 if missing else 0)
