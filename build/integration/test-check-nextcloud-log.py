#!/usr/bin/env python3
#
# SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
# SPDX-License-Identifier: AGPL-3.0-or-later

import importlib.util
import json
import unittest
from pathlib import Path

spec = importlib.util.spec_from_file_location("check_nextcloud_log", Path(__file__).with_name("check-nextcloud-log.py"))
checker = importlib.util.module_from_spec(spec)
spec.loader.exec_module(checker)


class CheckNextcloudLogTest(unittest.TestCase):
    def test_expected_invalid_filename_is_not_reported(self):
        expected = {
            "level": 3,
            "app": "webdav",
            "method": "MKCOL",
            "url": "/remote.php/dav/files/user0/com1",
            "message": '"com1" is a forbidden prefix for file or folder names.',
            "exception": {"Exception": r"OCA\DAV\Connector\Sabre\Exception\InvalidPath"},
        }
        unrelated = dict(expected, method="PUT")
        warning = {"level": 2, "app": "PHP", "message": "Undefined array key"}
        debug = {"level": 1, "message": "debug"}
        unexpected, count = checker.inspect_log(
            ["\n", json.dumps(expected), json.dumps(unrelated), json.dumps(warning), json.dumps(debug)]
        )
        self.assertEqual(1, count)
        self.assertEqual([(3, unrelated), (4, warning)], unexpected)

    def test_invalid_entries_are_reported(self):
        unexpected, count = checker.inspect_log(["not-json", "[]", '{"level": "3"}'])
        self.assertEqual(0, count)
        self.assertEqual([1, 2, 3], [line for line, _ in unexpected])


if __name__ == "__main__":
    unittest.main()
