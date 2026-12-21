# Adapted from Enom tests/test_package.py; MIT, Copyright (c) 2026 Autonomic Engineering.
import importlib.util
from pathlib import Path
import tempfile
import unittest
import hashlib
import contextlib
import io
import json
import sys
import os
from unittest import mock
import shutil
import stat
import zipfile

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT/'scripts'))
import installed_fixture
import native
import test_native
spec = importlib.util.spec_from_file_location('domains_build', ROOT/'scripts/build.py')
builder = importlib.util.module_from_spec(spec); spec.loader.exec_module(builder)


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


class PackageTests(unittest.TestCase):
    def test_release_contains_only_the_production_console(self):
        with tempfile.TemporaryDirectory(prefix='domains-console-') as temp:
            receipt = builder.build(ROOT/'Domains', Path(temp))
            with zipfile.ZipFile(Path(temp)/receipt['archive']) as package:
                self.assertEqual({name for name in package.namelist() if name.startswith('Domains/Console/')},
                                 {'Domains/Console/ClearNativeExpiry.php', 'Domains/Console/PriceMatch.php'})

    def test_synthetic_package_is_reproducible_with_verified_member_manifest(self):
        with tempfile.TemporaryDirectory(prefix='domains-package-test-') as temp:
            root = Path(temp)
            source = root/'Domains'; source.mkdir()
            (source/'Domains.php').write_text("<?php use Paymenter\\Extensions\\Servers\\Domains\\Contracts\\Driver; #[ExtensionMeta(version: '0.1.0')]")
            (source/'LICENSE').write_bytes((ROOT/'LICENSE').read_bytes())
            (source/'Contracts').mkdir(); (source/'Contracts/Driver.php').write_text('<?php namespace Paymenter\\Extensions\\Servers\\Domains\\Contracts; // synthetic')
            first = builder.build(source, root/'first')
            second = builder.build(source, root/'second')
            self.assertEqual(first, second)
            self.assertEqual((root/'first'/first['archive']).read_bytes(), (root/'second'/second['archive']).read_bytes())
            with zipfile.ZipFile(root/'first'/first['archive']) as package:
                self.assertEqual(set(package.namelist()), {'Domains/LICENSE', 'Domains/Domains.php', 'Domains/Contracts/Driver.php', builder.MANIFEST})
                self.assertEqual(set(package.namelist()), set(first['members']))

    def test_native_entrypoint_has_literal_version_metadata(self):
        self.assertEqual(builder.extension_version((ROOT/'Domains'/'Domains.php').read_bytes()), '0.1.0')

    def test_version_comes_only_from_literal_extension_metadata(self):
        decoys = "// version: '9.9.9'\n/* #[ExtensionMeta(version: '8.8.8')] */\n$text = \"version: '7.7.7'\";\n"
        with tempfile.TemporaryDirectory(prefix='domains-package-version-') as temp:
            source = Path(temp)/'Domains'; source.mkdir()
            (source/'LICENSE').write_bytes((ROOT/'LICENSE').read_bytes())
            for declaration in ["#[ExtensionMeta(version: '0.2.6')]",
                                '#[\\App\\Attributes\\ExtensionMeta(name: "Domains", version: "0.2.6",)]',
                                "#[Other(['version' => '1.0.0']), ExtensionMeta(description: 'a,b)', /* note */ version: '0.2.6')]"]:
                with self.subTest(declaration=declaration):
                    (source/'Domains.php').write_text('<?php\n' + decoys + declaration)
                    self.assertEqual(builder.runtime_members(source)[0], '0.2.6')
            for declaration in ["// version: '9.9.9'\n#[ExtensionMeta(version: VERSION)]",
                                "$text = \"version: '9.9.9'\"; #[ExtensionMeta(version: VERSION)]",
                                "#[ExtensionMeta(version: '0.2.6' . '-dev')]",
                                "#[ExtensionMeta(name: \"version: '0.2.6'\")]",
                                "#[Other(version: '0.2.6')]",
                                "// #[ExtensionMeta(version: '0.2.6')]",
                                "$text = \"#[ExtensionMeta(version: '0.2.6')]\";",
                                '$text = "{$items["#[ExtensionMeta(version: \'0.2.6\')]"]}";',
                                "?> #[ExtensionMeta(version: '0.2.6')]",
                                "// ?> #[ExtensionMeta(version: '0.2.6')]",
                                "/* #[ExtensionMeta(version: '0.2.6')]",
                                "$text = '#[ExtensionMeta(version: \\'0.2.6\\')]",
                                "#[ExtensionMeta(version: '0.2.6', version: '0.2.6')]",
                                "#[ExtensionMeta(version: '0.2.6')] #[ExtensionMeta(version: '0.2.6')]",
                                "#[ExtensionMeta(version: '0.2.6-dev')]",
                                "#[ExtensionMeta(version: '0.2.6')"]:
                with self.subTest(declaration=declaration):
                    (source/'Domains.php').write_text('<?php\n' + declaration)
                    with self.assertRaises(ValueError): builder.runtime_members(source)
            # PHP ends a line comment at ?>, so the next line is inline HTML rather than an attribute.
            (source/'Domains.php').write_text("<?php\n// ?>\n#[ExtensionMeta(version: '0.2.6')]")
            with self.assertRaisesRegex(ValueError, 'Inline HTML is unsupported'): builder.runtime_members(source)
            for unterminated in ["/* #[ExtensionMeta(version: '0.2.6')]", "#[ExtensionMeta(version: '0.2.6)]"]:
                with self.subTest(unterminated=unterminated):
                    (source/'Domains.php').write_text('<?php\n' + unterminated)
                    with self.assertRaisesRegex(ValueError, 'Unterminated comment or string'): builder.runtime_members(source)

    def test_missing_license_or_development_member_fails(self):
        with tempfile.TemporaryDirectory(prefix='domains-package-boundary-') as temp:
            source = Path(temp)/'Domains'; source.mkdir()
            (source/'Domains.php').write_text("<?php #[ExtensionMeta(version: '0.2.6')]")
            with self.assertRaises(ValueError): builder.runtime_members(source)
            (source/'LICENSE').write_bytes((ROOT/'LICENSE').read_bytes())
            (source/'tests').mkdir(); (source/'tests/secret.php').write_text('<?php')
            with self.assertRaises(ValueError): builder.runtime_members(source)
    def test_license_must_match_repository_bytes(self):
        with tempfile.TemporaryDirectory(prefix='domains-package-license-') as temp:
            source = Path(temp)/'Domains'; source.mkdir()
            (source/'Domains.php').write_text("<?php #[ExtensionMeta(version: '0.2.6')]")
            for license_bytes in [b'MIT License\n', (ROOT/'LICENSE').read_bytes() + b'Extra text\n']:
                with self.subTest(license_bytes=license_bytes):
                    (source/'LICENSE').write_bytes(license_bytes)
                    with self.assertRaisesRegex(ValueError, 'license must match'):
                        builder.runtime_members(source)
    def test_one_time_converter_is_excluded(self):
        with tempfile.TemporaryDirectory(prefix='domains-converter-package-') as temp:
            root = Path(temp)
            first = builder.build(ROOT/'Domains', root/'first')
            second = builder.build(ROOT/'Domains', root/'second')
            self.assertEqual(first, second)
            archive = root/'first'/first['archive']
            self.assertEqual(builder.verify(archive, first), first)
            with zipfile.ZipFile(archive) as package:
                self.assertEqual(set(package.namelist()), set(first['members']))
                for name in package.namelist():
                    self.assertFalse(any(p.lower() in {'scripts', 'tests', 'docs', '.github'} for p in Path(name).parts))
                    self.assertFalse(any('conversion' in p.lower() for p in Path(name).parts))
                    self.assertNotEqual(Path(name).name.lower(), 'readme.md')
                    self.assertEqual(first['members'][name], hashlib.sha256(package.read(name)).hexdigest())
                for name in ['Mail/DomainNotice.php', 'Presentation/OwnedDomain.php', 'routes/web.php', 'resources/views/search.blade.php', 'resources/help/owner-help.md', 'database/migrations/2026_11_23_000001_create_domains_schema.php']:
                    self.assertIn('Domains/'+name, package.namelist())
                self.assertNotIn('Domains/Catalogue/UpgradeConversion.php', package.namelist())
                for name in ['Catalogue/UpgradeConversion.php', 'Catalogue/UpgradeEvidence.php']:
                    self.assertNotIn('Domains/'+name, package.namelist())
                    self.assertFalse((ROOT/'Domains'/name).exists())
                self.assertEqual(package.read('Domains/LICENSE'), (ROOT/'LICENSE').read_bytes())
            source = root/'Domains'
            shutil.copytree(ROOT/'Domains', source)
            for name in ['Catalogue/UpgradeConversion.php', 'Catalogue/UpgradeConversionProbe.php', 'Catalogue/upgradeconversion.php']:
                with self.subTest(name=name):
                    script = source/name
                    script.write_bytes(b'<?php')
                    try:
                        with self.assertRaisesRegex(ValueError, 'Development or private files'):
                            builder.runtime_members(source)
                    finally:
                        script.unlink()
            (source/'Catalogue/conversion').mkdir()
            (source/'Catalogue/conversion/Apply.php').write_bytes(b'<?php')
            with self.assertRaisesRegex(ValueError, 'Development or private files'):
                builder.runtime_members(source)

    def test_conversion_files_are_refused(self):
        with tempfile.TemporaryDirectory(prefix='domains-conversion-paths-') as temp:
            root = Path(temp); source = root/'Domains'; source.mkdir()
            (source/'Domains.php').write_text("<?php use Paymenter\\Extensions\\Servers\\Domains\\Support\\Probe; #[ExtensionMeta(version: '0.1.0')]")
            (source/'LICENSE').write_bytes((ROOT/'LICENSE').read_bytes())
            (source/'Support').mkdir(); (source/'Support/Probe.php').write_bytes(b'<?php')
            clean = builder.build(source, root/'clean')
            with zipfile.ZipFile(root/'clean'/clean['archive']) as package:
                original = {name: package.read(name) for name in package.namelist() if name != builder.MANIFEST}
            for index, name in enumerate(['Support/UpgradeConversion.php', 'Catalogue/ConversionGate.php',
                                          'Support/2026_11_02_000048_add_offer_conversion.php']):
                script = source/name; script.parent.mkdir(exist_ok=True); script.write_bytes(b'<?php')
                try:
                    with self.subTest(name=name, boundary='build'):
                        with self.assertRaisesRegex(ValueError, 'Development or private files'):
                            builder.build(source, root/('build-'+str(index)))
                finally:
                    script.unlink()
                # A self-consistent ZIP and both manifests must not bypass runtime path validation.
                members = {**original, 'Domains/'+name: b'<?php'}
                members[builder.MANIFEST] = builder.json_bytes({'schema_version': 1, 'version': '0.1.0',
                    'license': 'MIT', 'members': builder.digests(members)})
                output = root/('verify-'+str(index)); output.mkdir(); archive = output/'Domains.zip'
                with zipfile.ZipFile(archive, 'w') as package:
                    for member, data in members.items():
                        entry = zipfile.ZipInfo(member); entry.external_attr = (stat.S_IFREG | 0o644) << 16
                        package.writestr(entry, data)
                receipt = {'schema_version': 1, 'version': '0.1.0', 'archive': archive.name,
                    'archive_sha256': hashlib.sha256(archive.read_bytes()).hexdigest(),
                    'archive_bytes': archive.stat().st_size, 'file_count': len(members),
                    'license': 'MIT', 'members': builder.digests(dict(sorted(members.items())))}
                (output/'manifest.json').write_bytes(builder.json_bytes(receipt))
                with self.subTest(name=name, boundary='--verify'), mock.patch.object(sys, 'argv', ['build.py', '--verify', str(archive)]), contextlib.redirect_stdout(io.StringIO()):
                    with self.assertRaisesRegex(ValueError, 'Development or private files'):
                        builder.main()

    def test_catalogue_requires_actual_runtime_reachability(self):
        with tempfile.TemporaryDirectory(prefix='domains-staged-runtime-') as temp:
            root = Path(temp)
            source = root/'Domains'; source.mkdir()
            (source/'Domains.php').write_text("<?php #[ExtensionMeta(version: '0.1.0')]")
            (source/'LICENSE').write_bytes((ROOT/'LICENSE').read_bytes())
            (source/'Catalogue').mkdir()
            (source/'Catalogue/Offer.php').write_text('<?php namespace Paymenter\\Extensions\\Servers\\Domains\\Catalogue;')
            with self.assertRaisesRegex(ValueError, 'outside the extension runtime layout'):
                builder.build(source, root/'dormant')
            (source/'Domains.php').write_text("<?php #[ExtensionMeta(version: '0.1.0')] use Paymenter\\Extensions\\Servers\\Domains\\Catalogue\\Offer;")
            receipt = builder.build(source, root/'staged')
            self.assertIn('Domains/Catalogue/Offer.php', receipt['members'])
            _, actual = builder.runtime_members(ROOT/'Domains')
            for name in ['CallerRouting', 'CatalogueActivation', 'Writer', 'OfferScheduler']:
                self.assertIn('Domains/Catalogue/'+name+'.php', actual)
            (source/'Unlisted').mkdir()
            (source/'Unlisted/Offer.php').write_text('<?php namespace Paymenter\\Extensions\\Servers\\Domains\\Unlisted;')
            with self.assertRaisesRegex(ValueError, 'outside the extension runtime layout'):
                builder.build(source, root/'unlisted')

    def test_unreachable_namespaced_trees_cannot_approve_themselves(self):
        with tempfile.TemporaryDirectory(prefix='domains-unreachable-') as temp:
            source = Path(temp)/'Domains'
            shutil.copytree(ROOT/'Domains', source)
            for root, other in [('Tools', 'Helpers'), ('Helpers', 'Tools')]:
                (source/root).mkdir()
                (source/root/'Import.php').write_text('<?php namespace '+builder.PREFIX+root+'; use '+builder.PREFIX+other+'\\Import;')
            with self.assertRaisesRegex(ValueError, 'outside the extension runtime layout'): builder.runtime_members(source)
            _, members = builder.runtime_members(ROOT/'Domains')
            members['Domains/Tools/Import.php'] = ('<?php namespace '+builder.PREFIX+'Tools;').encode()
            with self.assertRaisesRegex(ValueError, 'outside the extension runtime layout'): builder.validate_runtime(members)

    def test_referenced_roots_cannot_be_omitted(self):
        with tempfile.TemporaryDirectory(prefix='domains-runtime-roots-') as temp:
            source = Path(temp)/'Domains'
            shutil.copytree(ROOT/'Domains', source)
            for name in ['Mail', 'Presentation', 'Policies', 'routes', 'resources', 'database']:
                with self.subTest(name=name):
                    parked = Path(temp)/name
                    (source/name).rename(parked)
                    with self.assertRaisesRegex(ValueError, 'Runtime-referenced directory is missing'):
                        builder.runtime_members(source)
                    parked.rename(source/name)

    def test_non_runtime_paths_collisions_size_and_non_utf8_refused(self):
        with tempfile.TemporaryDirectory(prefix='domains-runtime-refusal-') as temp:
            source = Path(temp)/'Domains'
            shutil.copytree(ROOT/'Domains', source)
            for name in ['scripts/run.php', 'tests/probe.php', 'docs/note.php', '.github/ci.php', 'Support/convert-enom-05.php', 'Support/collect-conversion-evidence.php', 'Support/pin-source.php', 'Support/dev-tool.php', 'Support/conversion.php', 'Support/notes.md', 'resources/help/extra.md']:
                with self.subTest(name=name):
                    path = source/name
                    self.assertFalse(path.exists(), 'Refusal fixture must not replace a runtime file')
                    created_parent = not path.parent.exists(); path.parent.mkdir(exist_ok=True)
                    try:
                        with path.open('xb') as stream: stream.write(b'<?php')
                        with self.assertRaises(ValueError): builder.runtime_members(source)
                    finally:
                        path.unlink()
                        if created_parent: path.parent.rmdir()
            oversized = source/'Support/Oversized.php'
            oversized.write_bytes(b'x' * (builder.MAX_FILE_BYTES + 1))
            with self.assertRaisesRegex(ValueError, 'large'): builder.runtime_members(source)

    def test_case_collision_when_filesystem_supports_distinct_names(self):
        with tempfile.TemporaryDirectory(prefix='domains-case-collision-') as temp:
            source = Path(temp)/'Domains'; shutil.copytree(ROOT/'Domains', source)
            original = source/'Installation/Runtime/Runtime.php'; collision = source/'Installation/Runtime/Runtime.PHP'
            if collision.exists():
                self.skipTest('Filesystem cannot represent the case-colliding name')
            before = original.read_bytes()
            try:
                with collision.open('xb') as stream: stream.write(b'<?php')
                with self.assertRaisesRegex(ValueError, 'Case-colliding'): builder.runtime_members(source)
            finally:
                collision.unlink()
            self.assertEqual(original.read_bytes(), before)

    def test_non_utf8_member_without_filesystem_encoding_dependency(self):
        _, members = builder.runtime_members(ROOT/'Domains')
        members['Domains/Support/bad\udcff.php'] = b'<?php'
        with self.assertRaisesRegex(ValueError, 'Non-UTF-8'): builder.validate_runtime(members)

    def test_exact_serialized_archive_limit_before_creating_artifacts(self):
        with tempfile.TemporaryDirectory(prefix='domains-size-preflight-') as temp:
            root = Path(temp); source = root/'Domains'; source.mkdir()
            (source/'Domains.php').write_text("<?php use Paymenter\\Extensions\\Servers\\Domains\\Support\\Probe; #[ExtensionMeta(version: '0.1.0')]")
            (source/'LICENSE').write_bytes((ROOT/'LICENSE').read_bytes())
            (source/'Support').mkdir()
            for index in range(80):
                (source/'Support'/('LongMemberName'+str(index)+'.php')).write_bytes(b'<?php')
            receipt = builder.build(source, root/'baseline'); size = receipt['archive_bytes']
            with mock.patch.object(builder, 'MAX_ARCHIVE_BYTES', size - 1):
                with self.assertRaisesRegex(ValueError, 'oversized'): builder.build(source, root/'retry')
            self.assertEqual(list((root/'retry').iterdir()), [], 'No partial ZIP or receipt after preflight refusal')
            with mock.patch.object(builder, 'MAX_ARCHIVE_BYTES', size):
                self.assertEqual(builder.build(source, root/'retry'), receipt)

    def test_verify_archive_member_and_total_size_limits(self):
        with tempfile.TemporaryDirectory(prefix='domains-verify-sizes-') as temp:
            root = Path(temp); receipt = builder.build(ROOT/'Domains', root/'clean')
            archive = root/'clean'/receipt['archive']
            with mock.patch.object(builder, 'MAX_ARCHIVE_BYTES', archive.stat().st_size - 1):
                with self.assertRaisesRegex(ValueError, 'oversized archive'): builder.verify(archive)
            with zipfile.ZipFile(archive) as package:
                sizes = [entry.file_size for entry in package.infolist()]
            with mock.patch.object(builder, 'MAX_FILE_BYTES', max(sizes) - 1):
                with self.assertRaisesRegex(ValueError, 'member is unexpectedly large'): builder.verify(archive)
            with mock.patch.object(builder, 'MAX_TOTAL_BYTES', sum(sizes) - 1):
                with self.assertRaisesRegex(ValueError, 'tree is unexpectedly large'): builder.verify(archive)

    def test_verify_cli_requires_matching_adjacent_manifest(self):
        with tempfile.TemporaryDirectory(prefix='domains-cli-verify-') as temp:
            root = Path(temp); receipt = builder.build(ROOT/'Domains', root/'clean')
            archive = root/'clean'/receipt['archive']; adjacent = archive.parent/'manifest.json'
            with mock.patch.object(sys, 'argv', ['build.py', '--verify', str(archive)]), contextlib.redirect_stdout(io.StringIO()) as output:
                builder.main()
            self.assertTrue(json.loads(output.getvalue())['complete'])
            adjacent.write_bytes(builder.json_bytes(dict(receipt, archive_sha256='0'*64)))
            with mock.patch.object(sys, 'argv', ['build.py', '--verify', str(archive)]), contextlib.redirect_stdout(io.StringIO()):
                with self.assertRaisesRegex(ValueError, 'Release manifest does not match'): builder.main()

    def test_archive_tamper_and_unsafe_members_refused_before_install(self):
        with tempfile.TemporaryDirectory(prefix='domains-zip-refusal-') as temp:
            root = Path(temp)
            receipt = builder.build(ROOT/'Domains', root/'clean')
            clean = root/'clean'/receipt['archive']
            for name in ['Domains/Installation/Runtime/Runtime.php', builder.MANIFEST, 'Domains/scripts/conversion/Apply.php', '/Domains/escape.php', 'Domains/../escape.php', 'Domains/Installation/Runtime/runtime.php']:
                with self.subTest(name=name):
                    archive = root/'tampered.zip'
                    with zipfile.ZipFile(clean) as original, zipfile.ZipFile(archive, 'w') as changed:
                        for entry in original.infolist():
                            changed.writestr(entry, b'tampered' if entry.filename == name else original.read(entry))
                        if name not in original.namelist():
                            entry = zipfile.ZipInfo(name); entry.external_attr = (stat.S_IFREG | 0o644) << 16
                            changed.writestr(entry, b'<?php')
                    with self.assertRaises(ValueError): builder.verify(archive)
            with self.assertRaises(ValueError): builder.verify(clean, None)
            # A self-consistent inventory cannot excuse directory case collisions.
            with zipfile.ZipFile(clean) as original:
                members = {n: original.read(n) for n in original.namelist() if n != builder.MANIFEST}
            members['Domains/catalogue/Probe.php'] = b'<?php'
            members[builder.MANIFEST] = builder.json_bytes({'schema_version': 1, 'version': receipt['version'], 'license': 'MIT', 'members': builder.digests(members)})
            with zipfile.ZipFile(root/'collision.zip', 'w') as package:
                for name, data in members.items():
                    entry = zipfile.ZipInfo(name); entry.external_attr = (stat.S_IFREG | 0o644) << 16
                    package.writestr(entry, data)
            with self.assertRaisesRegex(ValueError, 'Case-colliding'): builder.verify(root/'collision.zip')
            wrong = dict(receipt, archive_sha256='0'*64)
            with self.assertRaises(ValueError): builder.verify(clean, wrong)

    def test_file_directory_conflict_is_refused_in_either_order(self):
        with tempfile.TemporaryDirectory(prefix='domains-package-conflict-') as temp:
            root = Path(temp)
            receipt = builder.build(ROOT/'Domains', root/'clean')
            with zipfile.ZipFile(root/'clean'/receipt['archive']) as original:
                members = {n: original.read(n) for n in original.namelist() if n != builder.MANIFEST}
            members['Domains/Installation/Runtime/Runtime.php/Probe.php'] = b'<?php'
            members[builder.MANIFEST] = builder.json_bytes({'schema_version': 1, 'version': receipt['version'], 'license': 'MIT', 'members': builder.digests(members)})
            for reverse in [False, True]:
                with self.subTest(reverse=reverse), zipfile.ZipFile(root/'conflict.zip', 'w') as package:
                    for name in sorted(members, reverse=reverse):
                        entry = zipfile.ZipInfo(name); entry.external_attr = (stat.S_IFREG | 0o644) << 16
                        package.writestr(entry, members[name])
                with self.assertRaisesRegex(ValueError, 'file/directory conflict'): builder.verify(root/'conflict.zip')

    def test_symlink_and_existing_artifact_refused(self):
        with tempfile.TemporaryDirectory(prefix='domains-package-links-') as temp:
            source = Path(temp)/'Domains'; source.mkdir()
            (source/'Domains.php').write_text("<?php #[ExtensionMeta(version: '0.2.6')]")
            (source/'LICENSE').write_bytes((ROOT/'LICENSE').read_bytes())
            (source/'linked.php').symlink_to(source/'Domains.php')
            with self.assertRaises(ValueError): builder.runtime_members(source)
            (source/'linked.php').unlink()
            output = Path(temp)/'output'; builder.build(source, output)
            with self.assertRaises(FileExistsError): builder.build(source, output)
    def test_output_inside_runtime_is_refused_before_creating_a_directory(self):
        with tempfile.TemporaryDirectory(prefix='domains-package-output-') as temp:
            source = Path(temp)/'Domains'; source.mkdir()
            (source/'Domains.php').write_text("<?php #[ExtensionMeta(version: '0.2.6')]")
            (source/'LICENSE').write_bytes((ROOT/'LICENSE').read_bytes())
            with self.assertRaises(ValueError): builder.build(source, source/'dist')
            self.assertFalse((source/'dist').exists())
    def test_symlinked_source_is_refused(self):
        with tempfile.TemporaryDirectory(prefix='domains-package-source-link-') as temp:
            root = Path(temp)
            source = root/'Domains'; source.mkdir()
            alias = root/'alias'; alias.symlink_to(source, target_is_directory=True)
            with self.assertRaisesRegex(ValueError, 'real Domains source'):
                builder.build(alias, root/'output')
            self.assertFalse((root/'output').exists())
    def test_output_inside_source_through_another_path_is_refused(self):
        with tempfile.TemporaryDirectory(prefix='domains-package-source-alias-') as temp:
            root = Path(temp)
            source = root/'real'/'Domains'; source.mkdir(parents=True)
            (source/'Domains.php').write_text("<?php #[ExtensionMeta(version: '0.2.6')]")
            (source/'LICENSE').write_bytes((ROOT/'LICENSE').read_bytes())
            alias = root/'alias'; alias.symlink_to(source.parent, target_is_directory=True)
            with self.assertRaisesRegex(ValueError, 'canonical output directory outside Domains/'):
                builder.build(alias/'Domains', source/'dist')
            self.assertFalse((source/'dist').exists())
    def test_private_filename_in_runtime_directory_refused(self):
        with tempfile.TemporaryDirectory(prefix='domains-package-private-') as temp:
            source = Path(temp)/'Domains'; source.mkdir()
            (source/'Domains.php').write_text("<?php #[ExtensionMeta(version: '0.2.6')]")
            (source/'LICENSE').write_bytes((ROOT/'LICENSE').read_bytes())
            (source/'Registrars').mkdir(); (source/'Registrars/sample.private.php').write_text('<?php')
            with self.assertRaises(ValueError): builder.runtime_members(source)


if __name__ == '__main__':
    unittest.main()
