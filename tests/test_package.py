# Adapted from Enom tests/test_package.py; MIT, Copyright (c) 2026 Autonomic Engineering.
import importlib.util
from pathlib import Path
import tempfile
import unittest
import hashlib
import sys
import shutil
import stat
import zipfile

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT/'scripts'))
spec = importlib.util.spec_from_file_location('domains_build', ROOT/'scripts/build.py')
builder = importlib.util.module_from_spec(spec); spec.loader.exec_module(builder)


class PackageTests(unittest.TestCase):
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
    def test_release_contains_only_the_production_console(self):
        with tempfile.TemporaryDirectory(prefix='domains-console-') as temp:
            receipt = builder.build(ROOT/'Domains', Path(temp))
            with zipfile.ZipFile(Path(temp)/receipt['archive']) as package:
                self.assertEqual({name for name in package.namelist() if name.startswith('Domains/Console/')},
                                 {'Domains/Console/ClearNativeExpiry.php', 'Domains/Console/LedgerCheck.php', 'Domains/Console/PriceMatch.php'})

    def test_missing_license_or_development_member_fails(self):
        with tempfile.TemporaryDirectory(prefix='domains-package-boundary-') as temp:
            source = Path(temp)/'Domains'; source.mkdir()
            (source/'Domains.php').write_text("<?php #[ExtensionMeta(version: '0.2.6')]")
            with self.assertRaises(ValueError): builder.runtime_members(source)
            (source/'LICENSE').write_bytes((ROOT/'LICENSE').read_bytes())
            (source/'tests').mkdir(); (source/'tests/secret.php').write_text('<?php')
            with self.assertRaises(ValueError): builder.runtime_members(source)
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

    def test_private_filename_in_runtime_directory_refused(self):
        with tempfile.TemporaryDirectory(prefix='domains-package-private-') as temp:
            source = Path(temp)/'Domains'; source.mkdir()
            (source/'Domains.php').write_text("<?php #[ExtensionMeta(version: '0.2.6')]")
            (source/'LICENSE').write_bytes((ROOT/'LICENSE').read_bytes())
            (source/'Registrars').mkdir(); (source/'Registrars/sample.private.php').write_text('<?php')
            with self.assertRaises(ValueError): builder.runtime_members(source)


if __name__ == '__main__':
    unittest.main()
