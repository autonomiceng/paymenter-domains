# MIT, Copyright (c) 2026 Autonomic Engineering.
"""Reuse only dependency bytes whose complete file identity is unchanged."""
import contextlib
import hashlib
import importlib.util
import io
import json
import mmap
import os
from pathlib import Path
import sys
import tempfile
import unittest
from unittest import mock

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'scripts'))
import native
import test_native
spec = importlib.util.spec_from_file_location('domains_runner', ROOT / 'scripts/test.py')
runner = importlib.util.module_from_spec(spec); spec.loader.exec_module(runner)


class NativeCacheTests(unittest.TestCase):
    def test_process_admission_reuses_only_unchanged_file_identity(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            (root/'file').write_bytes(b'original')
            with mock.patch.object(native.hashlib, 'file_digest', wraps=native.hashlib.file_digest) as digest:
                expected = native.admitted_vendor_hashes(root)
                self.assertEqual(native.admitted_vendor_hashes(root), expected)
                self.assertEqual(digest.call_count, 1, 'One full content admission per unchanged file')
                before = (root/'file').stat()
                (root/'file').write_bytes(b'modified')
                os.utime(root/'file', ns=(before.st_atime_ns, before.st_mtime_ns))
                self.assertNotEqual(native.admitted_vendor_hashes(root), expected,
                                    'Restoring mtime cannot hide a same-size edit')
                self.assertEqual(digest.call_count, 2)

    def test_named_test_runs_reuse_kept_digests_of_unchanged_files_and_complete_runs_hash_every_file(self):
        with tempfile.TemporaryDirectory() as temp:
            root, kept, pending = Path(temp)/'vendor', Path(temp)/'kept.json', Path(temp)/'pending.json'
            root.mkdir()
            for name in ('same', 'edited'):
                (root/name).write_bytes(b'original')
            expected = {name: hashlib.sha256(b'original').hexdigest() for name in ('same', 'edited')}
            def run(reuse):
                pending.unlink(missing_ok=True)
                with mock.patch.dict(native._VENDOR_ADMISSIONS, clear=True), mock.patch.dict(native._VENDOR_WATCHES, clear=True), \
                     mock.patch.object(native.hashlib, 'file_digest', wraps=native.hashlib.file_digest) as digest, \
                     native.keep_admission(root, kept, pending, reuse=reuse):
                    self.assertEqual(native.admitted_vendor_hashes(root, force=True), expected)
                if pending.exists():
                    pending.replace(kept)
                    return digest.call_count, True
                return digest.call_count, False
            self.assertEqual(run(True), (2, True), 'Nothing kept yet')
            self.assertEqual(run(True), (0, False), 'Unchanged files are not read again, and their digests not rewritten')
            before = (root/'edited').stat()
            (root/'edited').write_bytes(b'modified')
            os.utime(root/'edited', ns=(before.st_atime_ns, before.st_mtime_ns))
            expected['edited'] = hashlib.sha256(b'modified').hexdigest()
            self.assertEqual(run(True), (1, True), 'A write that restores mtime still changes ctime')
            self.assertEqual(run(False), (2, False), 'A complete run hashes every file itself')

    def test_ctime_change_during_a_scan_does_not_refuse_admission(self):
        # A chmod or chown elsewhere on a shared release tree changes only ctime mid-scan.
        class LaterCtime:
            def __init__(self, stat):
                self.stat = stat

            def __getattr__(self, name):
                return getattr(self.stat, name)

            @property
            def st_ctime_ns(self):
                return self.stat.st_ctime_ns + 1

        fstat = os.fstat
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            (root/'file').write_bytes(b'original')
            with mock.patch.object(native.os, 'fstat', lambda fd: LaterCtime(fstat(fd))):
                self.assertEqual(native.admitted_vendor_hashes(root), {'file': hashlib.sha256(b'original').hexdigest()})

    def test_unchanged_tree_avoids_walk_but_nested_mutation_invalidates_it(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            (root/'nested').mkdir()
            (root/'nested/file').write_bytes(b'original')
            expected = native.admitted_vendor_hashes(root)
            with mock.patch.object(native, '_vendor_inventory', wraps=native._vendor_inventory) as walk:
                self.assertEqual(expected, native.admitted_vendor_hashes(root))
                self.assertEqual(0, walk.call_count)
                (root/'nested/file').write_bytes(b'changed')
                self.assertNotEqual(expected, native.admitted_vendor_hashes(root))
                self.assertEqual(1, walk.call_count)

    def test_final_inventory_checks_memory_mapped_writes_without_notifications(self):
        import mmap
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            (root/'file').write_bytes(b'original')
            expected = native.admitted_vendor_hashes(root)
            with (root/'file').open('r+b') as stream, mmap.mmap(stream.fileno(), 0) as mapped:
                mapped[:] = b'modified'
                mapped.flush()
            self.assertNotEqual(expected, native.admitted_vendor_hashes(root, force=True))

    def test_watch_failure_and_overflow_never_reuse_the_inventory(self):
        from fixture_watch import UnchangedTree
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            (root/'file').write_bytes(b'original')
            native.admitted_vendor_hashes(root)
            watch = native._VENDOR_WATCHES[str(root)][0]
            with mock.patch('fixture_watch.os.read', return_value=b'overflow'), \
                 mock.patch.object(native, '_vendor_inventory', wraps=native._vendor_inventory) as walk:
                native.admitted_vendor_hashes(root)
                self.assertEqual(1, walk.call_count)
            self.assertFalse(watch.clean)
            with mock.patch.object(UnchangedTree, 'unchanged', return_value=False), \
                 mock.patch.object(native, '_vendor_inventory', wraps=native._vendor_inventory) as walk:
                native.admitted_vendor_hashes(root)
                self.assertEqual(1, walk.call_count)

    def test_process_admission_retains_exact_inventory_and_symlink_refusals(self):
        for change in ['add', 'remove', 'replace', 'link']:
            with self.subTest(change=change), tempfile.TemporaryDirectory() as temp:
                root = Path(temp)
                (root/'file').write_bytes(b'original')
                expected = native.admitted_vendor_hashes(root)
                if change == 'add':
                    (root/'.hidden').write_bytes(b'added')
                elif change == 'remove':
                    (root/'file').unlink()
                elif change == 'replace':
                    (root/'next').write_bytes(b'modified')
                    (root/'next').replace(root/'file')
                else:
                    (root/'linked').symlink_to(root/'file')
                if change == 'link':
                    with self.assertRaisesRegex(ValueError, 'Dependency symlinks are not accepted'):
                        native.admitted_vendor_hashes(root)
                else:
                    self.assertNotEqual(native.admitted_vendor_hashes(root), expected)

    def test_final_guard_walks_an_unchanged_shared_vendor_once_and_refuses_a_mapped_write(self):
        for write in (False, True):
            with self.subTest(write=write), tempfile.TemporaryDirectory() as temp:
                root = Path(temp); (root/'Domains').mkdir(); source = root/'source'; source.mkdir()
                digest, lock = test_native.NativeGuardTests().fixture(source)
                fixture, output = root/'fixture', root/'output'; output.mkdir()

                def command(*args, **kwargs):
                    if write:
                        # A writer outside the run, through a shared memory mapping that reports no modify event.
                        with (source/'vendor/autoload.php').open('r+b') as stream, mmap.mmap(stream.fileno(), 0) as mapped:
                            mapped[:] = b'<?ph!'
                    return b'', b'', 0, False
                with mock.patch.object(runner.native, 'ARCHIVE_SHA256', digest), mock.patch.object(runner.native, 'LOCK_SHA256', lock), \
                     mock.patch.object(runner, 'ROOT', root), mock.patch.object(runner, 'execute', side_effect=command), \
                     contextlib.redirect_stdout(io.StringIO()):
                    dependency = (str(source), runner.native.prepare(str(source), fixture, share_vendor=True))
                    env = {'PAYMENTER_TEST_FIXTURE': str(fixture), 'TMPDIR': str(output)}
                    with mock.patch.object(runner.native, '_vendor_inventory', wraps=runner.native._vendor_inventory) as walk:
                        code = runner.run([('native', ['probe'])], env, output, ['native'], {}, dependency)
                receipt = json.loads((output/'receipt.json').read_text())
                self.assertEqual((code, receipt['dependency_unchanged']), (1, False) if write else (0, True))
                # Unchanged, only the dependency check walks the shared tree and the fixture check reuses that walk.
                self.assertEqual(walk.call_count, 2 if write else 1)

if __name__ == '__main__':
    unittest.main()
