#!/usr/bin/env python3
#
# SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
#
"""Repack apps or the skeleton from an official Nextcloud server distribution."""

import argparse
import hashlib
import re
import shutil
import subprocess
import tarfile
import tempfile
import urllib.request
from pathlib import Path


RELEASES_URL = "https://download.nextcloud.com/server/releases/"


def select_release(index, version):
    """Prefer the exact stable version, otherwise an older patch in its series."""
    versions = {
        tuple(map(int, match))
        for match in re.findall(r'nextcloud-(\d+)\.(\d+)\.(\d+)\.tar\.bz2', index)
    }
    candidates = [
        candidate for candidate in versions
        if candidate[:2] == version[:2] and candidate <= version
    ]
    if not candidates:
        raise ValueError(f"No stable release at or below {version} in the same major/minor series")
    return ".".join(map(str, max(candidates)))


def download(url, destination):
    with urllib.request.urlopen(url, timeout=120) as response:
        with destination.open("wb") as output:
            while chunk := response.read(1024 * 1024):
                output.write(chunk)


def checksum_matches(source, checksum):
    fields = checksum.read_text().split()
    expected = fields[0] if fields else ""
    if not re.fullmatch(r"[a-fA-F0-9]{64}", expected):
        raise ValueError("Invalid upstream SHA256 checksum")
    with source.open("rb") as stream:
        actual = hashlib.file_digest(stream, "sha256").hexdigest()
    return actual == expected.lower()


def repack(source, checksum, output, component="support", checkout=None):
    """Verify the download and extract the selected component using safe tar filters."""
    if not checksum_matches(source, checksum):
        raise ValueError("Upstream distribution SHA256 checksum mismatch")

    component_path = {
        "support": "nextcloud/apps/support",
        "recommendations": "nextcloud/apps/recommendations",
        "skeleton": "nextcloud/core/skeleton",
        "apps": "nextcloud/apps",
    }[component]
    with tempfile.TemporaryDirectory(prefix=f"nextcloud-{component}-") as directory:
        root = Path(directory)
        with tarfile.open(source, "r:*") as archive:
            official_apps = []
            forked_apps = []
            if component == "apps":
                configured = subprocess.run(
                    [str(checkout / "build/update-configured-apps.sh"), "--list", "--forks"],
                    cwd=checkout, check=True, text=True, capture_output=True,
                ).stdout.split()
                tracked = subprocess.run(
                    ["git", "ls-files", "--stage", "-z", "--", "apps/"],
                    cwd=checkout, check=True, capture_output=True,
                ).stdout
                tracked_apps = set()
                for entry in tracked.split(b"\0"):
                    if not entry:
                        continue
                    metadata, path = entry.split(b"\t", 1)
                    parts = path.split(b"/", 2)
                    if len(parts) == 3 or (len(parts) == 2 and metadata.startswith(b"160000 ")):
                        tracked_apps.add(parts[1].decode("utf-8"))
                official_apps = sorted({
                    match.group(1)
                    for member in archive.getmembers()
                    if member.isfile()
                    for match in [re.fullmatch(
                        r"nextcloud/apps/([a-zA-Z0-9_][a-zA-Z0-9_.-]*)/appinfo/info\.xml",
                        member.name,
                    )]
                    if match
                })
                if not official_apps:
                    raise ValueError("Official distribution contains no apps")
                forked_apps = sorted(set(official_apps) & set(configured) - tracked_apps)
                for app in forked_apps:
                    if not (checkout / "apps" / app / "appinfo/info.xml").is_file():
                        raise ValueError(f"Configured fork {app} is missing from the checkout")
                official_apps = sorted(set(official_apps) - set(forked_apps) - tracked_apps)
            if component == "apps":
                selected = set(official_apps)
                members = [
                    member for member in archive.getmembers()
                    if len(parts := member.name.split("/", 3)) >= 3
                    and parts[:2] == ["nextcloud", "apps"] and parts[2] in selected
                ]
            else:
                members = [
                    member for member in archive.getmembers()
                    if member.name == component_path or member.name.startswith(component_path + "/")
                ]
            if component not in ("skeleton", "apps") and not any(
                member.name == component_path + "/appinfo/info.xml" and member.isfile()
                for member in members
            ):
                raise ValueError(f"Official distribution contains no {component} appinfo/info.xml")
            if component == "skeleton" and not any(
                (member.name == component_path and member.isdir())
                or (member.name.startswith(component_path + "/") and member.isfile())
                for member in members
            ):
                raise ValueError("Official distribution contains no skeleton directory")
            archive.extractall(root, members=members, filter="data")
        with tarfile.open(root / f"{component}.tar.xz", "w:xz") as archive:
            if component == "apps":
                for app in official_apps:
                    archive.add(root / component_path / app, arcname=f"{component_path}/{app}")
            else:
                archive.add(root / component_path, arcname=component_path)
        output.parent.mkdir(parents=True, exist_ok=True)
        shutil.move(str(root / f"{component}.tar.xz"), output)
    with output.open("rb") as stream:
        digest = hashlib.file_digest(stream, "sha256").hexdigest()
    output.with_name(output.name + ".sha256").write_text(f"{digest}  {output.name}\n")
    if component == "apps":
        (output.parent / ".official-apps").write_text("\n".join(official_apps) + "\n")
        (output.parent / ".official-forks").write_text("\n".join(forked_apps) + "\n")


def main():
    parser = argparse.ArgumentParser(
        description=(
            __doc__ + " Uses the exact stable version from version.php or the newest "
            "older patch in the same major/minor series; prereleases are not selected. "
            "Writes COMPONENT-nextcloud-VERSION.tar.xz and its SHA256 checksum. "
            "The apps component excludes tracked apps and configured forks and records selections "
            "in .official-apps and .official-forks in the output directory."
        ),
        epilog="Requires PHP and Python 3.12+. No app build or Nextcloud installation is needed.",
    )
    parser.add_argument("checkout", nargs="?", type=Path, default=Path("."))
    parser.add_argument("output_dir", nargs="?", type=Path, default=Path("."))
    parser.add_argument(
        "--component", choices=("support", "recommendations", "skeleton", "apps"), default="support",
        help="Component to package (default: support).",
    )
    parser.add_argument(
        "--use-cache", type=Path, metavar="FOLDER",
        help=(
            "Reuse server tarballs in FOLDER when they match the freshly downloaded "
            "upstream SHA256 checksum; download and cache missing or mismatched files. "
            "The release index and checksum still require network access."
        ),
    )
    args = parser.parse_args()
    try:
        result = subprocess.run(
            ["php", "-r",
             'require $argv[1]; echo implode(".", array_slice($OC_Version, 0, 3));',
             str(args.checkout.resolve() / "version.php")],
            check=True, text=True, capture_output=True,
        )
        if not re.fullmatch(r"\d+\.\d+\.\d+", result.stdout):
            raise ValueError("Invalid OC_Version in version.php")
        version = tuple(map(int, result.stdout.split(".")))
        with tempfile.TemporaryDirectory(prefix="nextcloud-release-") as directory:
            work = Path(directory)
            download(RELEASES_URL, work / "index")
            release = select_release((work / "index").read_text(), version)
            name = f"nextcloud-{release}.tar.bz2"
            print(f"Using official Nextcloud {release} for checkout {result.stdout}", flush=True)
            download(RELEASES_URL + name + ".sha256", work / "checksum")
            source = work / name
            if args.use_cache is not None:
                args.use_cache.mkdir(parents=True, exist_ok=True)
                source = args.use_cache / name
                if source.is_file() and checksum_matches(source, work / "checksum"):
                    print(f"Using cached {source}", flush=True)
                else:
                    if source.exists():
                        print(f"Cached {source} has a checksum mismatch; downloading again", flush=True)
                    with tempfile.TemporaryDirectory(
                        prefix=".nextcloud-release-", dir=args.use_cache,
                    ) as staging:
                        pending = Path(staging) / name
                        download(RELEASES_URL + name, pending)
                        if not checksum_matches(pending, work / "checksum"):
                            raise ValueError("Upstream distribution SHA256 checksum mismatch")
                        pending.replace(source)
            else:
                download(RELEASES_URL + name, source)
            output = args.output_dir.resolve() / f"{args.component}-nextcloud-{release}.tar.xz"
            repack(source, work / "checksum", output, args.component, args.checkout.resolve())
            print(f"Created {output}")
    except (OSError, ValueError, tarfile.TarError, subprocess.CalledProcessError) as error:
        parser.exit(1, f"ERROR: {error}\n")


if __name__ == "__main__":
    main()
