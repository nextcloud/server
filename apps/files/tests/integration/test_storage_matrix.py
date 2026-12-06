#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
import itertools
import json
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path
from unittest.mock import Mock, patch

from storage_matrix import FIXTURE_MARKER, Fixture, STEPS, UnconfirmedOperation
from trash_storage_matrix import run


ROOT = Path(__file__).parent
BASE = "https://example.test/nextcloud"
SCOPE = {"server": BASE, "user": "qa", "format": 1}


class StorageMatrixTest(unittest.TestCase):
    def test_unknown_worker_result_retains_the_fixture(self):
        fixture = Fixture(BASE, "", "qa")
        fixture.request = Mock(return_value=b"")
        fixture.operation = Mock(side_effect=UnconfirmedOperation("batch still running"))
        row = fixture.scenario(("source", "target", "server"))
        self.assertIn("still running", row["error"])
        self.assertEqual(len(row["retained_paths"]), 2)
        self.assertEqual(row["passed"], [])
        self.assertFalse(any(call.args[0] == "DELETE" for call in fixture.request.call_args_list))

    def test_journal_completeness(self):
        cases = list(itertools.product(("dav", "server"), ("file", "directory")))
        for runner, transfer in (("storage_matrix.py", True), ("trash_storage_matrix.py", False)):
            with self.subTest(runner=runner), tempfile.TemporaryDirectory() as tmp:
                root = Path(tmp)
                mounts = root / "mounts.json"
                mounts.write_text('[""]', encoding="utf-8")
                journal = root / "results.jsonl"
                args = [sys.executable, str(ROOT / runner), "--base", BASE, "--user", "qa",
                        "--mounts-json", str(mounts), "--check-only", "--journal", str(journal)]
                if transfer:
                    args.append("--full")
                def check(expected):
                    result = subprocess.run(args, capture_output=True, text=True)
                    self.assertEqual(result.returncode, 1 if expected else 0, result.stderr)
                    self.assertEqual(len(json.loads(result.stderr)["missing"]), expected)
                def write(mode, kind, **overrides):
                    record = {"source": "", "target": "", "passed": STEPS} if transfer else {"mount": "", "passed": True}
                    with journal.open("a", encoding="utf-8") as file:
                        print(json.dumps({**record, "scope": SCOPE, "mode": mode, "object": kind, **overrides}), file=file)
                check(4)
                write(*cases[0])
                write(*cases[0])
                if transfer:
                    write(*cases[1], cleanup_errors=["fixture directory remains"])
                check(3)
                for case in cases[1:]:
                    write(*case)
                check(0)
                write(*cases[0], scope={**SCOPE, "user": "another-account"})
                result = subprocess.run(args, capture_output=True, text=True)
                self.assertNotEqual(result.returncode, 0)
                self.assertIn("another server, account, or test format", result.stderr)

    def test_trash_only_removes_identified_fixture(self):
        fixture = Fixture(BASE, "", "qa")
        base = fixture.dav_prefix + "trashbin/qa/trash/"
        fixture.request = Mock(side_effect=(b"x" * 193, FIXTURE_MARKER + bytes(193 - len(FIXTURE_MARKER)), b"", b""))
        with tempfile.TemporaryDirectory() as tmp, patch("trash_storage_matrix.inventory", return_value={
            ("", "file"): [(1, base + "other"), (2, base + "fixture")],
        }):
            missing = run(fixture, Path(tmp) / "trash.jsonl", mounts=[""])
            self.assertEqual(len(missing), 3)
        deletes = [call.args[1] for call in fixture.request.call_args_list if call.args[0] == "DELETE"]
        self.assertEqual(deletes, [fixture.origin + base + "fixture"])


if __name__ == "__main__":
    unittest.main()
