#!/usr/bin/env python3
#
# SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
# SPDX-License-Identifier: AGPL-3.0-or-later

import json
import sys
from pathlib import Path


def is_expected(entry):
    return (
        entry.get("level") == 3
        and entry.get("app") == "webdav"
        and entry.get("method") == "MKCOL"
        and entry.get("url") == "/remote.php/dav/files/user0/com1"
        and entry.get("message") == '"com1" is a forbidden prefix for file or folder names.'
        and isinstance(entry.get("exception"), dict)
        and entry["exception"].get("Exception") == r"OCA\DAV\Connector\Sabre\Exception\InvalidPath"
    )


def inspect_log(lines):
    unexpected = []
    expected = 0
    for number, line in enumerate(lines, 1):
        if not line.strip():
            continue
        try:
            entry = json.loads(line)
        except json.JSONDecodeError:
            unexpected.append((number, "Invalid JSON log entry"))
            continue
        if not isinstance(entry, dict) or type(entry.get("level")) is not int:
            unexpected.append((number, "Log entry has no numeric level"))
        elif entry["level"] >= 2:
            if is_expected(entry):
                expected += 1
            else:
                unexpected.append((number, entry))
    return unexpected, expected


def main(path):
    with Path(path).open(encoding="utf-8") as log:
        unexpected, expected = inspect_log(log)
    print(f"Nextcloud log: {len(unexpected)} unexpected warning/error entries, {expected} expected entries")
    for number, entry in unexpected:
        print(f"Line {number}: {json.dumps(entry, ensure_ascii=True)}")
    if unexpected:
        print(f"::warning::Nextcloud log contains {len(unexpected)} unexpected warning/error entries; see log check output.")


if __name__ == "__main__":
    if len(sys.argv) != 2:
        sys.exit(f"Usage: {sys.argv[0]} <nextcloud.log>")
    main(sys.argv[1])
