#!/usr/bin/env python3
#
# SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
# SPDX-License-Identifier: AGPL-3.0-or-later

import hashlib
import importlib.util
import io
import itertools
import os
from pathlib import Path
import shlex
import subprocess
import tarfile
import tempfile
import unittest
from unittest.mock import patch


SPEC = importlib.util.spec_from_file_location(
    "pack_support", Path(__file__).resolve().parents[1] / "pack-support-app.py"
)
PACK = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(PACK)


class SupportTest(unittest.TestCase):
    def test_download(self):
        with tempfile.TemporaryDirectory() as directory:
            target = Path(directory) / "download"
            with patch.object(PACK.urllib.request, "urlopen", return_value=io.BytesIO(b"archive")):
                PACK.download("https://example.invalid/archive", target)
            self.assertEqual(target.read_bytes(), b"archive")

    def test_release_selection(self):
        index = "\n".join(f'nextcloud-{version}.tar.bz2' for version in (
            "34.0.9", "35.0.1", "35.0.2", "35.0.3rc1", "35.0.4", "35.1.0", "36.0.0",
        ))
        self.assertEqual(PACK.select_release(index, (35, 0, 2)), "35.0.2")
        self.assertEqual(PACK.select_release(index, (35, 0, 3)), "35.0.2")
        with self.assertRaisesRegex(ValueError, "No stable release"):
            PACK.select_release(index, (33, 0, 1))

    def test_repack_and_checksum(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            source = root / "server.tar.bz2"
            with tarfile.open(source, "w:bz2") as archive:
                for name in (
                    "nextcloud/apps/support/appinfo/info.xml",
                    "nextcloud/apps/support/COPYING",
                    "nextcloud/apps/files/other",
                    "nextcloud/config/config.php",
                ):
                    data = name.encode()
                    member = tarfile.TarInfo(name)
                    member.size = len(data)
                    archive.addfile(member, io.BytesIO(data))
            checksum = root / "checksum"
            checksum.write_text(hashlib.sha256(source.read_bytes()).hexdigest() + "  server.tar.bz2")
            output = root / "dist/support.tar.xz"
            PACK.repack(source, checksum, output)
            with tarfile.open(output, "r:xz") as archive:
                names = archive.getnames()
                self.assertIn("nextcloud/apps/support/appinfo/info.xml", names)
                self.assertEqual(archive.extractfile("nextcloud/apps/support/COPYING").read(),
                                 b"nextcloud/apps/support/COPYING")
                self.assertTrue(all(name == "nextcloud/apps/support"
                                    or name.startswith("nextcloud/apps/support/")
                                    for name in names))
            self.assertEqual(output.with_name(output.name + ".sha256").read_text(),
                             f"{hashlib.sha256(output.read_bytes()).hexdigest()}  {output.name}\n")
            checksum.write_text("0" * 64)
            with self.assertRaisesRegex(ValueError, "mismatch"):
                PACK.repack(source, checksum, output)
            checksum.write_text("invalid")
            with self.assertRaisesRegex(ValueError, "Invalid"):
                PACK.repack(source, checksum, output)
            checksum.write_text("")
            with self.assertRaisesRegex(ValueError, "Invalid"):
                PACK.repack(source, checksum, output)

    def test_official_apps_exclude_forks_and_validate_checkout(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            checkout = root / "checkout"
            (checkout / "build").mkdir(parents=True)
            (checkout / "build/update-configured-apps.sh").symlink_to(
                Path(__file__).resolve().parents[1] / "update-configured-apps.sh"
            )
            subprocess.run(["git", "init", "-q", str(checkout)], check=True)
            tracked_info = checkout / "apps/files/appinfo/info.xml"
            tracked_info.parent.mkdir(parents=True)
            tracked_info.write_text("tracked")
            subprocess.run(["git", "add", "apps/files"], cwd=checkout, check=True)
            subprocess.run(
                ["git", "update-index", "--add", "--cacheinfo",
                 f"160000,{'1' * 40},apps/notifications"],
                cwd=checkout, check=True,
            )
            source = root / "server.tar"
            with tarfile.open(source, "w") as archive:
                for app in ("files", "activity", "logreader", "text", "support",
                            "notifications"):
                    for name in ("appinfo/info.xml", "content"):
                        data = f"official {app} {name}".encode()
                        member = tarfile.TarInfo(f"nextcloud/apps/{app}/{name}")
                        member.size = len(data)
                        archive.addfile(member, io.BytesIO(data))
            checksum = root / "checksum"
            checksum.write_text(hashlib.sha256(source.read_bytes()).hexdigest())
            output = root / "dist/apps.tar.xz"
            with self.assertRaisesRegex(ValueError, "Configured fork logreader is missing"):
                PACK.repack(source, checksum, output, "apps", checkout)
            self.assertFalse(output.exists())
            for app in ("logreader", "text"):
                info = checkout / "apps" / app / "appinfo/info.xml"
                info.parent.mkdir(parents=True)
                info.write_text("fork")
            PACK.repack(source, checksum, output, "apps", checkout)
            self.assertEqual((output.parent / ".official-apps").read_text().split(),
                             ["activity", "support"])
            self.assertEqual((output.parent / ".official-forks").read_text().split(),
                             ["logreader", "text"])
            with tarfile.open(output, "r:xz") as archive:
                names = archive.getnames()
                self.assertEqual(archive.extractfile("nextcloud/apps/activity/content").read(),
                                 b"official activity content")
                self.assertFalse(any(name.startswith(("nextcloud/apps/logreader/",
                                                      "nextcloud/apps/text/",
                                                      "nextcloud/apps/files/",
                                                      "nextcloud/apps/notifications/"))
                                     for name in names))
            self.assertEqual(output.with_name(output.name + ".sha256").read_text(),
                             f"{hashlib.sha256(output.read_bytes()).hexdigest()}  {output.name}\n")

    def test_official_apps_reject_missing_and_unsafe_members(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            checkout = root / "checkout"
            (checkout / "build").mkdir(parents=True)
            (checkout / "build/update-configured-apps.sh").symlink_to(
                Path(__file__).resolve().parents[1] / "update-configured-apps.sh"
            )
            subprocess.run(["git", "init", "-q", str(checkout)], check=True)
            source = root / "server.tar"
            checksum = root / "checksum"
            output = root / "apps.tar.xz"
            for unsafe in (False, True):
                with tarfile.open(source, "w") as archive:
                    if unsafe:
                        archive.addfile(tarfile.TarInfo("nextcloud/apps/files/appinfo/info.xml"))
                        link = tarfile.TarInfo("nextcloud/apps/files/outside")
                        link.type = tarfile.SYMTYPE
                        link.linkname = "/etc"
                        archive.addfile(link)
                checksum.write_text(hashlib.sha256(source.read_bytes()).hexdigest())
                with self.assertRaises((ValueError, tarfile.FilterError)):
                    PACK.repack(source, checksum, output, "apps", checkout)
                self.assertFalse(output.exists())

    def test_skeleton_repack(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            source = root / "server.tar.bz2"
            with tarfile.open(source, "w:bz2") as archive:
                for name, data in (
                    ("nextcloud/core/skeleton/welcome.txt", b"welcome"),
                    ("nextcloud/core/skeleton/Templates/example.txt", b"template"),
                    ("nextcloud/core/skeleton-other/not-included", b"other"),
                    ("nextcloud/apps/support/appinfo/info.xml", b"support"),
                ):
                    member = tarfile.TarInfo(name)
                    member.size = len(data)
                    archive.addfile(member, io.BytesIO(data))
            checksum = root / "checksum"
            checksum.write_text(hashlib.sha256(source.read_bytes()).hexdigest())
            output = root / "dist/skeleton-nextcloud-35.0.2.tar.xz"
            PACK.repack(source, checksum, output, "skeleton")
            with tarfile.open(output, "r:xz") as archive:
                self.assertTrue(all(name == "nextcloud/core/skeleton"
                                    or name.startswith("nextcloud/core/skeleton/")
                                    for name in archive.getnames()))
                archive.extractall(root / "install", filter="data")
            self.assertEqual((root / "install/nextcloud/core/skeleton/welcome.txt").read_bytes(),
                             b"welcome")
            self.assertEqual(
                (root / "install/nextcloud/core/skeleton/Templates/example.txt").read_bytes(),
                b"template",
            )
            self.assertEqual(output.with_name(output.name + ".sha256").read_text(),
                             f"{hashlib.sha256(output.read_bytes()).hexdigest()}  {output.name}\n")
            checksum.write_text("0" * 64)
            with self.assertRaisesRegex(ValueError, "mismatch"):
                PACK.repack(source, checksum, output, "skeleton")

    def test_recommendations_repack(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            source = root / "server.tar"
            checksum = root / "checksum"
            output = root / "recommendations.tar.xz"
            for state in ("missing", "unsafe", "valid"):
                with self.subTest(state=state):
                    with tarfile.open(source, "w") as archive:
                        archive.addfile(tarfile.TarInfo("nextcloud/apps/support/appinfo/info.xml"))
                        if state != "missing":
                            archive.addfile(tarfile.TarInfo(
                                "nextcloud/apps/recommendations/appinfo/info.xml",
                            ))
                        if state == "unsafe":
                            link = tarfile.TarInfo("nextcloud/apps/recommendations/outside")
                            link.type = tarfile.SYMTYPE
                            link.linkname = "/etc"
                            archive.addfile(link)
                    checksum.write_text(hashlib.sha256(source.read_bytes()).hexdigest())
                    if state != "valid":
                        with self.assertRaises((ValueError, tarfile.FilterError)):
                            PACK.repack(source, checksum, output, "recommendations")
                        self.assertFalse(output.exists())
                        continue
                    PACK.repack(source, checksum, output, "recommendations")
                    with tarfile.open(output, "r:xz") as archive:
                        names = archive.getnames()
                        self.assertIn("nextcloud/apps/recommendations/appinfo/info.xml", names)
                        self.assertTrue(all(name == "nextcloud/apps/recommendations"
                                            or name.startswith("nextcloud/apps/recommendations/")
                                            for name in names))
                    self.assertEqual(output.with_name(output.name + ".sha256").read_text(),
                                     f"{hashlib.sha256(output.read_bytes()).hexdigest()}  {output.name}\n")

    def test_recommendations_main_uses_selected_release_and_cache(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / "version.php").write_text("<?php $OC_Version = [35, 0, 3, 0];")
            cache = root / "cache"
            cache.mkdir()
            source = cache / "nextcloud-35.0.2.tar.bz2"
            with tarfile.open(source, "w:bz2") as archive:
                archive.addfile(tarfile.TarInfo("nextcloud/apps/recommendations/appinfo/info.xml"))
            urls = []

            def download(url, destination):
                urls.append(url)
                if url == PACK.RELEASES_URL:
                    destination.write_text("nextcloud-35.0.2.tar.bz2")
                elif url.endswith(".sha256"):
                    destination.write_text(hashlib.sha256(source.read_bytes()).hexdigest())
                else:
                    self.fail("A valid cached archive should not be downloaded")

            argv = ["pack-support-app.py", str(root), str(root / "dist"),
                    "--component", "recommendations", "--use-cache", str(cache)]
            with patch.object(PACK, "download", download), patch("sys.argv", argv):
                PACK.main()
            self.assertEqual(urls, [PACK.RELEASES_URL,
                                    PACK.RELEASES_URL + source.name + ".sha256"])
            self.assertTrue((root / "dist/recommendations-nextcloud-35.0.2.tar.xz").is_file())

    def test_skeleton_missing_and_unsafe_members(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            for unsafe in (False, True):
                source = root / "server.tar"
                with tarfile.open(source, "w") as archive:
                    if unsafe:
                        archive.addfile(tarfile.TarInfo("nextcloud/core/skeleton/welcome.txt"))
                        link = tarfile.TarInfo("nextcloud/core/skeleton/outside")
                        link.type = tarfile.SYMTYPE
                        link.linkname = "/etc"
                        archive.addfile(link)
                checksum = root / "checksum"
                checksum.write_text(hashlib.sha256(source.read_bytes()).hexdigest())
                with self.assertRaises((ValueError, tarfile.FilterError)):
                    PACK.repack(source, checksum, root / "skeleton.tar.xz", "skeleton")
                self.assertFalse((root / "skeleton.tar.xz").exists())

    def test_empty_skeleton_directory(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            source = root / "server.tar"
            with tarfile.open(source, "w") as archive:
                member = tarfile.TarInfo("nextcloud/core/skeleton")
                member.type = tarfile.DIRTYPE
                archive.addfile(member)
            checksum = root / "checksum"
            checksum.write_text(hashlib.sha256(source.read_bytes()).hexdigest())
            output = root / "skeleton.tar.xz"
            PACK.repack(source, checksum, output, "skeleton")
            with tarfile.open(output, "r:xz") as archive:
                self.assertEqual(archive.getnames(), ["nextcloud/core/skeleton"])
                self.assertTrue(archive.getmember("nextcloud/core/skeleton").isdir())

    def test_skeleton_main_uses_selected_release_and_cache(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / "version.php").write_text("<?php $OC_Version = [35, 0, 3, 0];")
            cache = root / "cache"
            cache.mkdir()
            source = cache / "nextcloud-35.0.2.tar.bz2"
            with tarfile.open(source, "w:bz2") as archive:
                archive.addfile(tarfile.TarInfo("nextcloud/core/skeleton/welcome.txt"))
            urls = []

            def download(url, destination):
                urls.append(url)
                if url == PACK.RELEASES_URL:
                    destination.write_text("nextcloud-35.0.2.tar.bz2")
                elif url.endswith(".sha256"):
                    destination.write_text(hashlib.sha256(source.read_bytes()).hexdigest())
                else:
                    self.fail("A valid cached archive should not be downloaded")

            argv = ["pack-support-app.py", str(root), str(root / "dist"),
                    "--component", "skeleton", "--use-cache", str(cache)]
            with patch.object(PACK, "download", download), patch("sys.argv", argv):
                PACK.main()
            self.assertEqual(urls, [PACK.RELEASES_URL,
                                    PACK.RELEASES_URL + source.name + ".sha256"])
            self.assertTrue((root / "dist/skeleton-nextcloud-35.0.2.tar.xz").is_file())

    def test_main_downloads_selected_release(self):
        for state in ("disabled", "missing", "valid", "mismatched"):
            with self.subTest(cache=state), tempfile.TemporaryDirectory() as directory:
                root = Path(directory)
                (root / "version.php").write_text("<?php $OC_Version = [35, 0, 3, 0];")
                source = root / "fixture.tar.bz2"
                with tarfile.open(source, "w:bz2") as archive:
                    archive.addfile(tarfile.TarInfo("nextcloud/apps/support/appinfo/info.xml"))
                cache = root / "cache folder"
                cached = cache / "nextcloud-35.0.2.tar.bz2"
                if state in ("valid", "mismatched"):
                    cache.mkdir()
                    cached.write_bytes(source.read_bytes() if state == "valid" else b"old archive")
                urls = []

                def download(url, destination):
                    urls.append(url)
                    if url == PACK.RELEASES_URL:
                        destination.write_text("nextcloud-35.0.2.tar.bz2 nextcloud-36.0.0.tar.bz2")
                    elif url.endswith(".sha256"):
                        destination.write_text(hashlib.sha256(source.read_bytes()).hexdigest())
                    else:
                        destination.write_bytes(source.read_bytes())

                argv = ["pack-support-app.py", str(root), str(root / "dist")]
                if state != "disabled":
                    argv.extend(["--use-cache", str(cache)])
                with patch.object(PACK, "download", download), patch("sys.argv", argv):
                    PACK.main()
                expected = [
                    PACK.RELEASES_URL,
                    PACK.RELEASES_URL + "nextcloud-35.0.2.tar.bz2.sha256",
                ]
                if state != "valid":
                    expected.append(PACK.RELEASES_URL + "nextcloud-35.0.2.tar.bz2")
                self.assertEqual(urls, expected)
                self.assertTrue((root / "dist/support-nextcloud-35.0.2.tar.xz").is_file())
                if state != "disabled":
                    self.assertEqual(cached.read_bytes(), source.read_bytes())
                    self.assertEqual(list(cache.iterdir()), [cached])
                    urls.clear()
                    with patch.object(PACK, "download", download), patch("sys.argv", argv):
                        PACK.main()
                    self.assertEqual(urls, expected[:2])
                else:
                    self.assertFalse(cache.exists())

    def test_cache_failures_preserve_existing_files(self):
        for existing in (False, True):
            for failure in ("interrupted", "mismatched", "invalid checksum"):
                with self.subTest(existing=existing, failure=failure), \
                        tempfile.TemporaryDirectory() as directory:
                    root = Path(directory)
                    (root / "version.php").write_text("<?php $OC_Version = [35, 0, 3, 0];")
                    cache = root / "cache"
                    cache.mkdir()
                    cached = cache / "nextcloud-35.0.2.tar.bz2"
                    if existing:
                        cached.write_bytes(b"old archive")

                    def download(url, destination):
                        if url == PACK.RELEASES_URL:
                            destination.write_text("nextcloud-35.0.2.tar.bz2")
                        elif url.endswith(".sha256"):
                            destination.write_text("invalid" if failure == "invalid checksum"
                                                   else "0" * 64)
                        else:
                            destination.write_bytes(b"incomplete download")
                            if failure == "interrupted":
                                raise OSError("Download interrupted")

                    argv = ["pack-support-app.py", str(root), str(root / "dist"),
                            "--use-cache", str(cache)]
                    with patch.object(PACK, "download", download), patch("sys.argv", argv), \
                            patch.object(PACK, "repack") as repack:
                        with self.assertRaises(SystemExit) as error:
                            PACK.main()
                        self.assertEqual(error.exception.code, 1)
                        repack.assert_not_called()
                    if existing:
                        self.assertEqual(cached.read_bytes(), b"old archive")
                    self.assertEqual(list(cache.iterdir()), [cached] if existing else [])
                    self.assertFalse((root / "dist").exists())

    def test_make_cache_option(self):
        for target, cache in itertools.product(
            ("distribution-support", "distribution-recommendations", "distribution-skeleton",
             "distribution-official-apps"),
            (None, "", "cache folder")
        ):
            with self.subTest(target=target, cache=cache):
                variables = ["WORKDIR=work folder", "DISTDIR=dist"]
                if cache is not None:
                    variables.append(f"SUPPORT_CACHE={cache}")
                command = subprocess.check_output(
                    ["make", "--no-print-directory", "-n", target,
                     *variables],
                    cwd=Path(__file__).resolve().parents[2], text=True,
                )
                args = shlex.split(command)
                if target == "distribution-skeleton":
                    self.assertIn("--component skeleton", command)
                elif target == "distribution-recommendations":
                    self.assertIn("--component recommendations", command)
                elif target == "distribution-official-apps":
                    self.assertIn("--component apps", command)
                if cache is None:
                    self.assertEqual(args[-2:], ["--use-cache", "work folder"])
                elif cache:
                    self.assertEqual(args[-2:], ["--use-cache", cache])
                else:
                    self.assertNotIn("--use-cache", args)

    def test_make_app_targets_exclude_official_apps(self):
        root = Path(__file__).resolve().parents[2]
        for target in ("distribution-cafevdb", "distribution-owned", "distribution-git",
                       "distribution-no-git", "distribution-legacy", "distribution-single"):
            with self.subTest(target=target):
                command = subprocess.check_output(
                    ["make", "--no-print-directory", "-n", target, "ONLY=support,recommendations"],
                    cwd=root, text=True,
                )
                args = shlex.split(command.replace("\\\n", " "))
                exclusions = " ".join(args[index + 1] for index, value in enumerate(args)
                                      if value == "--exclude")
                if target == "distribution-single":
                    for app in ("support", "recommendations"):
                        self.assertIn(app, exclusions.replace(",", " ").split())
                else:
                    self.assertIn(".official-apps", exclusions)

    def test_distribution_includes_official_apps(self):
        command = subprocess.check_output(
            ["make", "--no-print-directory", "-n", "distribution"],
            cwd=Path(__file__).resolve().parents[2], text=True,
        )
        self.assertIn("--component apps", command)
        self.assertNotIn("--component recommendations", command)

    def test_make_packages_disabled_forks_without_official_duplicates(self):
        project = Path(__file__).resolve().parents[2]
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / "build").mkdir()
            (root / "build/update-configured-apps.sh").symlink_to(
                project / "build/update-configured-apps.sh"
            )
            for app in ("files", "activity", "logreader", "text", "custom", "disabled", "bav"):
                info = root / "apps" / app / "appinfo/info.xml"
                info.parent.mkdir(parents=True)
                info.write_text(f"local {app}")
            for app in ("logreader", "text"):
                (root / "apps" / app / ".git").mkdir()
            subprocess.run(["git", "init", "-q", str(root)], check=True)
            subprocess.run(["git", "add", "apps/files"], cwd=root, check=True)
            source = root / "server.tar"
            with tarfile.open(source, "w") as archive:
                for app in ("files", "activity", "logreader", "text"):
                    data = f"official {app}".encode()
                    member = tarfile.TarInfo(f"nextcloud/apps/{app}/appinfo/info.xml")
                    member.size = len(data)
                    archive.addfile(member, io.BytesIO(data))
            checksum = root / "checksum"
            checksum.write_text(hashlib.sha256(source.read_bytes()).hexdigest())
            output = root / "dist"
            PACK.repack(source, checksum, output / "apps-official.tar.xz", "apps", root)
            bin_dir = root / "bin"
            bin_dir.mkdir()
            php = bin_dir / "php"
            php.write_text('#!/bin/sh\nprintf \'{"disabled":{"logreader":"1",'
                           '"text":"1","disabled":"1"}}\'\n')
            php.chmod(0o755)
            env = dict(os.environ, PATH=f"{bin_dir}{os.pathsep}{os.environ['PATH']}")
            subprocess.run(
                ["make", "--no-print-directory", "-f", str(project / "Makefile"),
                 "-o", "distribution-official-apps", "distribution-no-git",
                 "distribution-legacy", "distribution-owned", f"TOOLDIR={project / 'build'}",
                 f"DISTDIR={output}",
                 "DISTPAR=1", "OVERRIDE_CMDS="],
                cwd=root, env=env, check=True, capture_output=True, text=True,
            )
            contents = {}
            for path in output.glob("*.tar.xz"):
                with tarfile.open(path, "r:xz") as archive:
                    for member in archive.getmembers():
                        if member.isfile() and member.name.endswith("/appinfo/info.xml"):
                            self.assertNotIn(member.name, contents)
                            contents[member.name] = archive.extractfile(member).read()
            self.assertEqual(contents, {
                "nextcloud/apps/activity/appinfo/info.xml": b"official activity",
                "nextcloud/apps/logreader/appinfo/info.xml": b"local logreader",
                "nextcloud/apps/text/appinfo/info.xml": b"local text",
                "nextcloud/apps/custom/appinfo/info.xml": b"local custom",
                "nextcloud/apps/bav/appinfo/info.xml": b"local bav",
            })

    def test_core_export_preserves_tracked_apps(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            checkout = root / "checkout"
            checkout.mkdir()
            for name in ("apps/support/appinfo/info.xml", "apps/recommendations/appinfo/info.xml",
                         "apps/files/appinfo/info.xml", "apps/text/appinfo/info.xml", "version.php"):
                path = checkout / name
                path.parent.mkdir(parents=True, exist_ok=True)
                path.write_text("<?php $OC_Version = [35, 0, 3, 0];" if name == "version.php"
                                else name)
            subprocess.run(["git", "init", "-q", str(checkout)], check=True)
            subprocess.run(["git", "add", "."], cwd=checkout, check=True)
            subprocess.run(["git", "-c", "user.name=Test", "-c", "user.email=test@example.invalid",
                            "-c", "commit.gpgsign=false", "commit", "-qm", "fixture"],
                           cwd=checkout, check=True)
            bin_dir = root / "bin"
            bin_dir.mkdir()
            for name in ("composer", "npm"):
                tool = bin_dir / name
                tool.write_text("#!/bin/sh\nexit 0\n")
                tool.chmod(0o755)
            env = dict(os.environ, PATH=f"{bin_dir}{os.pathsep}{os.environ['PATH']}")
            output = root / "dist"
            subprocess.run([str(Path(__file__).resolve().parents[1] / "make-nextcloud-dist.sh"),
                            str(checkout), str(output)], env=env, check=True,
                           capture_output=True, text=True)
            archive_path, = output.glob("*.tar.xz")
            with tarfile.open(archive_path, "r:xz") as archive:
                names = archive.getnames()
            self.assertIn("nextcloud/apps/text/appinfo/info.xml", names)
            for app in ("support", "recommendations", "files"):
                self.assertIn(f"nextcloud/apps/{app}/appinfo/info.xml", names)

    def test_missing_support_and_unsafe_members(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            for unsafe in (False, True):
                source = root / "server.tar"
                with tarfile.open(source, "w") as archive:
                    if unsafe:
                        archive.addfile(tarfile.TarInfo("nextcloud/apps/support/appinfo/info.xml"))
                        link = tarfile.TarInfo("nextcloud/apps/support/outside")
                        link.type = tarfile.SYMTYPE
                        link.linkname = "/etc"
                        archive.addfile(link)
                checksum = root / "checksum"
                checksum.write_text(hashlib.sha256(source.read_bytes()).hexdigest())
                with self.assertRaises((ValueError, tarfile.FilterError)):
                    PACK.repack(source, checksum, root / "support.tar.xz")
                self.assertFalse((root / "support.tar.xz").exists())


if __name__ == "__main__":
    unittest.main()
