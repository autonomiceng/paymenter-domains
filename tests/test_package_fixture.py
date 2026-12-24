# MIT, Copyright (c) 2026 Autonomic Engineering.
import os
from pathlib import Path
import shutil
import sys
import tempfile
import unittest
from unittest import mock

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT/'scripts'))
import installed_fixture
import native
import test_native


class InstalledFixtureTests(unittest.TestCase):
    def fixture(self, root):
        fixture = root / "fixture"
        (fixture / "vendor").mkdir(parents=True)
        (fixture / "vendor/autoload.php").write_text("<?php // synthetic dependency")
        (fixture / "app").mkdir()
        (fixture / "app/state").write_text("pristine")
        views = fixture / "themes/default/views/vendor"
        views.mkdir(parents=True)
        (views / "component.blade.php").write_text("native view")
        return fixture

    def test_scenarios_share_vendor_but_never_mutable_app_or_database(self):
        with tempfile.TemporaryDirectory() as temporary:
            fixture = self.fixture(Path(temporary))
            for scenario in ("one", "two"):
                with installed_fixture.application(fixture, scenario) as (root, app):
                    self.assertTrue((app / "vendor").is_symlink())
                    self.assertTrue(
                        (app / "vendor/autoload.php").samefile(
                            fixture / "vendor/autoload.php"
                        )
                    )
                    self.assertEqual((app / "app/state").read_text(), "pristine")
                    self.assertEqual((app / "themes/default/views/vendor/component.blade.php").read_text(), "native view")
                    self.assertFalse((root / "scenario.sqlite").exists())
                    (app / "app/state").write_text("changed")
                    (root / "scenario.sqlite").touch()
                self.assertFalse(root.exists())
            self.assertEqual((fixture / "app/state").read_text(), "pristine")

    def test_runner_app_holds_one_lifecycle_after_private_copies(self):
        with tempfile.TemporaryDirectory() as temporary:
            fixture = self.fixture(Path(temporary))
            with installed_fixture.application(fixture, "case", verify_vendor=False) as (root, runner):
                (root / installed_fixture.DISPOSABLE).write_text(runner.name)
                with installed_fixture.lifecycle(runner, "first", private_copy=True) as (_, app):
                    self.assertNotEqual(app, runner)
                    (app / "app/state").write_text("changed")
                with installed_fixture.lifecycle(runner, "second") as (state, app):
                    self.assertEqual((app, (app / "app/state").read_text()), (runner, "pristine"))
                    self.assertTrue(state.is_relative_to(runner.parent))
                for private_copy in (False, True):
                    with self.assertRaisesRegex(RuntimeError, "already holds"):
                        with installed_fixture.lifecycle(runner, "third", private_copy=private_copy):
                            pass

    def test_shared_vendor_mutation_is_refused_even_after_scenario_failure(self):
        with tempfile.TemporaryDirectory() as temporary:
            fixture = self.fixture(Path(temporary))
            with self.assertRaisesRegex(RuntimeError, "changed shared vendor"):
                with installed_fixture.application(fixture, "mutation") as (_, app):
                    (app / "vendor/autoload.php").write_text("<?php // changed")
                    raise ValueError("scenario failed")

    def test_package_cache_reuses_verified_bytes_and_invalidates_source_changes(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            source = root / "Domains"
            shutil.copytree(ROOT / "Domains", source)
            fixture = self.fixture(root)
            with mock.patch.dict(
                os.environ, {"PAYMENTER_TEST_FIXTURE": str(fixture)}
            ), mock.patch.object(
                installed_fixture.build, "build", wraps=installed_fixture.build.build
            ) as build:
                first = installed_fixture.package(source, root / "first")
                second = installed_fixture.package(source, root / "second")
                self.assertEqual(first, second)
                self.assertEqual(build.call_count, 1)
                self.assertEqual(
                    (root / "first").resolve(), (root / "second").resolve()
                )
                entry = source / "Domains.php"
                entry.write_text(entry.read_text() + "\n// Changed source fixture.\n")
                changed = installed_fixture.package(source, root / "changed")
                self.assertEqual(build.call_count, 2)
                self.assertNotEqual(first["archive_sha256"], changed["archive_sha256"])
                (root / "first" / first["archive"]).write_bytes(b"corrupt cached ZIP")
                entry.write_text(
                    entry.read_text().removesuffix("\n// Changed source fixture.\n")
                )
                with self.assertRaises(
                    (ValueError, installed_fixture.build.zipfile.BadZipFile)
                ):
                    installed_fixture.package(source, root / "refused")

    def test_serial_installed_fixture_borrows_verified_vendor_and_detects_changes(self):
        with tempfile.TemporaryDirectory() as temp:
            source = Path(temp) / "source"
            source.mkdir()
            digest, lock = test_native.NativeGuardTests().fixture(source)
            copy = Path(temp) / "copy"
            with mock.patch.object(native, "ARCHIVE_SHA256", digest), mock.patch.object(
                native, "LOCK_SHA256", lock
            ):
                snapshot = native.prepare(source, copy, share_vendor=True)
                self.assertTrue((copy / "vendor").is_symlink())
                self.assertEqual((copy / "vendor").resolve(), source / "vendor")
                self.assertEqual(native.verify(source)[1], snapshot)
                (copy / "config/app.php").write_text("<?php // scenario-local")
                self.assertEqual(native.verify(source)[1], snapshot)
                (copy / "vendor/autoload.php").write_text("<?php // forbidden mutation")
                self.assertNotEqual(native.verify(source)[1], snapshot)


if __name__ == '__main__':
    unittest.main()
