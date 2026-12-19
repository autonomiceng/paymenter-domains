# MIT, Copyright (c) 2026 Autonomic Engineering. Synthetic dependency guard cases.
import io
import os
import subprocess
import json
from pathlib import Path
import sys
import shutil
import tarfile
import tempfile
import unittest
from unittest import mock

sys.path.insert(0, str(Path(__file__).resolve().parents[1]/'scripts'))
import native
import bootstrap


class BootstrapTests(unittest.TestCase):
    def prepare(self, root, native_mode=False):
        with mock.patch.object(tempfile, 'tempdir', str(root)), mock.patch.dict(os.environ, {'LD_LIBRARY_PATH': str(root)}):
            return bootstrap.prepare(native=native_mode)

    def test_native_bootstrap_reports_gd_library_load_failure_and_cleans_runtime(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            # Shadow the host library without changing it. PHP must report the actual loader failure.
            (root/'libgd.so.3').write_bytes(b'not a shared library')
            with self.assertRaisesRegex(RuntimeError, r'GD.*libgd3') as failure:
                self.prepare(root, native_mode=True)
            self.assertIn(str(root/'libgd.so.3'), str(failure.exception))
            self.assertIn('file too short', str(failure.exception))
            self.assertEqual(list(root.glob('php-runtime-*')), [])

    def test_provider_bootstrap_does_not_need_gd(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            (root/'libgd.so.3').write_bytes(b'not a shared library')
            for _ in range(2):
                runtime, binary, extension = self.prepare(root)
                try:
                    self.assertTrue(binary.is_file())
                    self.assertTrue(extension.is_file())
                    subprocess.run([binary, '-n', '-d', 'extension='+str(extension), '-r',
                                    'exit(extension_loaded("curl") && !extension_loaded("gd") ? 0 : 1);'],
                                   env=dict(os.environ, LD_LIBRARY_PATH=str(root)), check=True)
                finally:
                    shutil.rmtree(runtime)


class NativeGuardTests(unittest.TestCase):
    def fixture(self, root):
        package = {'name': 'synthetic/library', 'version': '1.0.0', 'dist': {'reference': 'synthetic'}}
        members = {'composer.lock': json.dumps({'packages': [package], 'packages-dev': []}).encode(),
                   'config/app.php': b"<?php return ['version' => 'development'];", 'bootstrap/app.php': b'<?php'}
        archive = io.BytesIO()
        with tarfile.open(fileobj=archive, mode='w') as tar:
            for name, payload in members.items():
                path = root/name; path.parent.mkdir(parents=True, exist_ok=True); path.write_bytes(payload)
                entry = tarfile.TarInfo("Paymenter-"+native.COMMIT+"/"+name); entry.size = len(payload); tar.addfile(entry, io.BytesIO(payload))
        (root/'vendor/composer').mkdir(parents=True)
        (root/'vendor/autoload.php').write_text('<?php')
        (root/'vendor/composer/installed.json').write_text(json.dumps({'packages': [package]}))
        (root/'.paymenter-source.tar').write_bytes(archive.getvalue())
        return native.hashlib.sha256(archive.getvalue()).hexdigest(), native.hashlib.sha256(members['composer.lock']).hexdigest()

    def test_pristine_export_copies_without_modifying_dependency(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)/'source'; root.mkdir()
            digest, lock = self.fixture(root)
            with mock.patch.object(native, 'ARCHIVE_SHA256', digest), mock.patch.object(native, 'LOCK_SHA256', lock):
                before = native.hashes(root)
                native.prepare(str(root), Path(temp)/'copy')
                self.assertEqual(native.hashes(root), before)
                self.assertIn('development', (Path(temp)/'copy/config/app.php').read_text())
                self.assertTrue((Path(temp)/'copy/.domains-fixture.json').is_file())

    def test_ae_export_is_the_pinned_tree_and_refuses_missing_or_changed_source(self):
        with tempfile.TemporaryDirectory() as temp, mock.patch.dict(os.environ):
            ae, root = Path(temp)/'ae', Path(temp)/'domains'
            for name, text in {'extension/AeStripe/AeStripe.php': '<?php', 'extension/AeStripe/run.sh': '',
                               native.AE_HTTP: '<?php class StripeHttp {}',
                               'paymenter.version': (Path(native.__file__).parents[1]/'paymenter.version').read_text()}.items():
                (ae/name).parent.mkdir(parents=True, exist_ok=True); (ae/name).write_text(text)
            (ae/'extension/AeStripe/run.sh').chmod(0o755); root.mkdir()
            # The fixture repository ignores the caller's Git location, so a hook's GIT_DIR never receives its commit.
            clean = {key: value for key, value in os.environ.items() if not key.startswith('GIT_')}
            git = lambda *args: subprocess.run(['git', '-C', str(ae), '-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.test',
                                                '-c', 'commit.gpgsign=false', *args], check=True, capture_output=True, text=True, env=clean).stdout.strip()
            git('init', '-q'); git('add', '.'); git('commit', '-qm', 'Synthetic AE')
            os.environ.pop('DOMAINS_TEST_AE', None)
            with mock.patch.object(native, 'AE_COMMIT', git('rev-parse', 'HEAD')):
                with self.assertRaisesRegex(ValueError, r'^Native tests need AE Stripe .*DOMAINS_TEST_AE'): native.ae_source(root)
                # A caller's GIT_DIR, as a Git hook sets, does not redirect the export away from DOMAINS_TEST_AE.
                os.environ['DOMAINS_TEST_AE'], os.environ['GIT_DIR'] = str(ae), str(root/'caller.git')
                self.assertEqual(native.ae_source(root), {'ae_sha': native.AE_COMMIT, 'ae_tree': git('rev-parse', 'HEAD:extension/AeStripe'),
                                                          'ae_http_sha256': native.hashlib.sha256((ae/native.AE_HTTP).read_bytes()).hexdigest(),
                                                          'paymenter_pin': native.COMMIT})
                fake = root/'.cache/ae-pair'/native.AE_HTTP
                self.assertEqual(fake.read_bytes(), (ae/native.AE_HTTP).read_bytes())
                fake.write_text('<?php // changed')
                with self.assertRaisesRegex(ValueError, r'not the tree of pinned AE'): native.ae_source(root)
                fake.write_bytes((ae/native.AE_HTTP).read_bytes())
                (root/'.cache/ae-pair/extension/AeStripe/AeStripe.php').write_text('<?php // changed')
                with self.assertRaisesRegex(ValueError, r'not the tree of pinned AE'): native.ae_source(root)

    def test_installed_modified_missing_linked_and_wrong_vendor_rejected(self):
        for failure in ['env', 'cache', 'source', 'missing', 'symlink', 'vendor', 'archive_missing', 'archive_link', 'archive_digest', 'lock']:
            with self.subTest(failure=failure), tempfile.TemporaryDirectory() as temp:
                root = Path(temp); digest, lock = self.fixture(root)
                if failure == 'env': (root/'.env').write_text('synthetic')
                if failure == 'cache': (root/'bootstrap/cache').mkdir(); (root/'bootstrap/cache/config.php').write_text('<?php')
                if failure == 'source': (root/'config/app.php').write_text('<?php changed')
                if failure == 'missing': (root/'vendor/autoload.php').unlink()
                if failure == 'symlink': (root/'vendor/linked.php').symlink_to(root/'config/app.php')
                if failure == 'vendor': (root/'vendor/composer/installed.json').write_text('{"packages":[]}')
                if failure == 'archive_missing': (root/'.paymenter-source.tar').unlink()
                if failure == 'archive_link':
                    (root/'.paymenter-source.tar').rename(root/'original.tar')
                    (root/'.paymenter-source.tar').symlink_to(root/'original.tar')
                if failure == 'archive_digest': digest = 'wrong'
                if failure == 'lock': lock = 'wrong'
                with mock.patch.object(native, 'ARCHIVE_SHA256', digest), mock.patch.object(native, 'LOCK_SHA256', lock), self.assertRaises(ValueError):
                    native.verify(root)

    def test_malformed_installed_metadata_is_validation_failure(self):
        for data in [{}, {'packages': None}, {'packages': [None]}, {'packages': [{}]},
                     {'packages': [{'name': 'synthetic/library', 'version': '1.0.0', 'dist': None}]}]:
            with self.subTest(data=data), tempfile.TemporaryDirectory() as temp:
                root = Path(temp); digest, lock = self.fixture(root)
                (root/'vendor/composer/installed.json').write_text(json.dumps(data))
                with mock.patch.object(native, 'ARCHIVE_SHA256', digest), mock.patch.object(native, 'LOCK_SHA256', lock), self.assertRaises(ValueError):
                    native.verify(root)

    def test_hashes_track_nested_hidden_added_changed_and_removed_files(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp); (root/'a').mkdir(); (root/'empty').mkdir()
            files = {'a/file': b'nested', 'a.txt': b'peer', '.hidden': b'hidden'}
            for name, payload in files.items(): (root/name).write_bytes(payload)
            expected = {name: native.hashlib.sha256(files[name]).hexdigest() for name in sorted(files, key=Path)}
            before = native.hashes(root)
            self.assertEqual(before, expected)
            self.assertEqual(list(before), list(expected))
            (root/'a/file').write_bytes(b'changed')
            self.assertNotEqual(native.hashes(root), before)
            (root/'a/file').write_bytes(files['a/file'])
            (root/'extra').write_bytes(b'added')
            self.assertNotEqual(native.hashes(root), before)
            (root/'extra').unlink(); (root/'.hidden').unlink()
            self.assertNotEqual(native.hashes(root), before)

    def test_hashes_refuse_file_directory_broken_and_looping_symlinks(self):
        for shape in ['file', 'directory', 'broken', 'loop', 'nested']:
            with self.subTest(shape=shape), tempfile.TemporaryDirectory() as temp:
                parent = Path(temp); root = parent/'tree'; root.mkdir()
                (parent/'outside').mkdir(); (parent/'outside/file').write_bytes(b'outside')
                targets = {'file': parent/'outside/file', 'directory': parent/'outside',
                           'broken': parent/'missing', 'loop': root/'linked', 'nested': parent/'outside/file'}
                link = root/'nested/linked' if shape == 'nested' else root/'linked'
                link.parent.mkdir(exist_ok=True); link.symlink_to(targets[shape])
                with self.assertRaisesRegex(ValueError, r'^Dependency symlinks are not accepted\.$'): native.hashes(root)

    def test_worker_fixture_keeps_pristine_files_and_exact_vendor_inventory(self):
        for failure in ['source', 'file_link', 'parent_link', 'vendor', 'added', 'missing', 'vendor_link', 'nested_link']:
            with self.subTest(failure=failure), tempfile.TemporaryDirectory() as temp:
                root = Path(temp)/'fixture'; root.mkdir(); self.fixture(root)
                snapshot = native.hashes(root)
                (root/'generated').mkdir(); (root/'generated/cache.php').write_text('<?php')
                (root/'installed-extension').symlink_to(root/'generated')
                native.verify(root, fixture_snapshot=snapshot)
                if failure == 'source': (root/'config/app.php').write_text('changed')
                if failure == 'file_link':
                    path = root/'config/app.php'; saved = Path(temp)/'saved'; saved.write_bytes(path.read_bytes())
                    path.unlink(); path.symlink_to(saved)
                if failure in ['parent_link', 'vendor_link']:
                    path = root/('config' if failure == 'parent_link' else 'vendor')
                    saved = Path(temp)/'saved'; path.rename(saved); path.symlink_to(saved, target_is_directory=True)
                if failure == 'vendor': (root/'vendor/autoload.php').write_text('changed')
                if failure == 'added': (root/'vendor/extra.php').write_text('<?php')
                if failure == 'missing': (root/'vendor/autoload.php').unlink()
                if failure == 'nested_link': (root/'vendor/extra').symlink_to(root/'generated')
                expected = (r'Fixture dependency changed: config/app\.php' if failure == 'source'
                            else r'Fixture dependency path is linked\.' if failure in ['file_link', 'parent_link', 'vendor_link']
                            else r'Dependency symlinks are not accepted\.' if failure == 'nested_link'
                            else r'Fixture vendor inventory changed\.')
                with self.assertRaisesRegex(ValueError, '^'+expected+'$'): native.verify(root, fixture_snapshot=snapshot)

    def test_relative_or_symlink_source_refused(self):
        with self.assertRaisesRegex(ValueError, r'^Use a canonical pristine development dependency\.$'): native.verify(Path('relative'))
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp); (root/'alias').symlink_to(root, target_is_directory=True)
            with self.assertRaisesRegex(ValueError, r'^Use a canonical pristine development dependency\.$'): native.verify(root/'alias')


if __name__ == '__main__':
    unittest.main()
