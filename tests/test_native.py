# MIT, Copyright (c) 2026 Autonomic Engineering. Synthetic dependency guard cases.
import io
import json
from pathlib import Path
import sys
import tarfile
import tempfile
import unittest
from unittest import mock

sys.path.insert(0, str(Path(__file__).resolve().parents[1]/'scripts'))
import native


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


if __name__ == '__main__':
    unittest.main()
