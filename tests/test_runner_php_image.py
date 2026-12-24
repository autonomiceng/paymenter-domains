"""Verify reuse and cleanup of the runner's extracted PHP suite image and kept vendor opcodes."""
# MIT, Copyright (c) 2026 Autonomic Engineering.
import hashlib
import json
import os
from pathlib import Path
import stat
import sys
import tempfile
import unittest
from unittest import mock

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT/'scripts'))
import php_suite
import test_workers


class PhpImageTests(unittest.TestCase):
    def test_image_extraction_is_reused_only_for_the_same_image(self):
        self.addCleanup(os.umask, os.umask(0o077))
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            source = root/'source'
            source.mkdir()
            version = source/'version'
            binaries = source/'bin'
            binaries.mkdir()
            binaries.chmod(0o755)
            executable = binaries/'php'
            executable.touch()
            executable.chmod(0o755)
            image_id = root/'image-id'
            exports = root/'exports'
            docker = root/'docker'
            docker.write_text("""#!/bin/sh
case "$1" in
    image) cat "$IMAGE_ID" ;;
    create) printf '%s\\n' container ;;
    export) printf '%s\\n' export >> "$EXPORTS"; tar -C "$IMAGE_SOURCE" -cf - version bin ;;
    rm) ;;
    *) exit 99 ;;
esac
""")
            docker.chmod(0o700)
            env = dict(XDG_CACHE_HOME=str(root/'cache'), PATH=str(root)+os.pathsep+os.environ['PATH'],
                       IMAGE_SOURCE=str(source), IMAGE_ID=str(image_id), EXPORTS=str(exports))
            cache = root/'cache/domains-php-suite'
            abandoned = cache/'extract-interrupted'
            with mock.patch.dict(os.environ, env):
                for image, contents, count in [('sha256:first', 'one', 1), ('sha256:first', 'changed', 1),
                                               ('sha256:second', 'two', 2)]:
                    image_id.write_text(image)
                    version.write_text(contents)
                    version.chmod(0o644)
                    if image == 'sha256:second':
                        legacy = cache/('image-'+hashlib.sha256(image.encode()).hexdigest())
                        legacy.mkdir(mode=0o700)
                        (legacy/'version').write_text('stale')
                    abandoned.mkdir(parents=True)
                    (abandoned/'partial').touch()
                    with tempfile.TemporaryDirectory(dir=root) as bundle:
                        with php_suite.image_root(Path(bundle)) as (rootfs, inspected):
                            self.assertEqual(inspected, image)
                            self.assertEqual((rootfs/'version').read_text(), 'one' if count == 1 else 'two')
                            for path, mode in [('.', 0o755), ('bin', 0o755), ('bin/php', 0o755), ('version', 0o644)]:
                                self.assertEqual(stat.S_IMODE((rootfs/path).stat().st_mode), mode, path)
                            (rootfs/'mount-target').mkdir()
                    self.assertFalse(abandoned.exists())
                    self.assertEqual(exports.read_text().splitlines(), ['export']*count)

    def test_vendor_opcodes_are_kept_only_from_a_finished_build_of_an_unchanged_dependency(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            vendor = root/'release/vendor'
            vendor.mkdir(parents=True)
            cache = root/'cache/domains-php-suite'
            def run(image, *, built=True, unchanged=True, receipt=True):
                output = Path(tempfile.mkdtemp(dir=root))
                with php_suite.vendor_opcodes(image, ROOT, vendor, output) as (opcodes, kept):
                    if not kept:
                        self.assertEqual(opcodes, output/'vendor-opcodes')
                        (opcodes/'system').mkdir()
                        (opcodes/'system/autoload.php.bin').write_text(image)
                        if built:
                            (opcodes/php_suite.VENDOR_BUILT).touch()
                    if receipt:
                        (output/'receipt.json').write_text(json.dumps({'dependency_unchanged': unchanged}))
                self.assertFalse((output/'vendor-opcodes').exists(), 'A build is published or removed')
                return opcodes, kept
            with mock.patch.dict(os.environ, XDG_CACHE_HOME=str(root/'cache')):
                for refused in ({'built': False}, {'unchanged': False}, {'receipt': False}):
                    self.assertFalse(run('sha256:first', **refused)[1])
                    self.assertEqual(list(cache.glob('opcodes-*')), [], refused)
                published, kept = run('sha256:first')
                self.assertFalse(kept)
                published, = cache.glob('opcodes-*')
                stale = cache/'opcodes-stale'
                stale.mkdir()
                os.utime(stale, (0, 0))
                os.utime(published, (0, 0))
                self.assertEqual(run('sha256:first'), (published, True))
                self.assertEqual((published/'system/autoload.php.bin').read_text(), 'sha256:first')
                self.assertFalse(run('sha256:second')[1], 'Another image compiles its own')
                self.assertFalse(stale.exists(), 'A key unused for a day is removed')
                self.assertEqual(len(set(cache.glob('opcodes-*'))-{published}), 1, 'One used since stays')
                with self.assertRaises(RuntimeError), php_suite.vendor_opcodes('sha256:third', ROOT, vendor, root) as (opcodes, _):
                    (opcodes/php_suite.VENDOR_BUILT).touch()
                    raise RuntimeError('run failed')
                self.assertFalse((root/'vendor-opcodes').exists())
                self.assertEqual(len(list(cache.glob('opcodes-*'))), 2)

    def test_runs_read_the_shared_vendor_tree_from_kept_opcodes_and_compile_it_once(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            vendor = root/'release/vendor'
            vendor.mkdir(parents=True)
            fixture = root/'fixture'
            fixture.mkdir()
            (fixture/'vendor').symlink_to(vendor, target_is_directory=True)
            kept = root/'kept'
            kept.mkdir()
            compiled = []
            def compile_opcodes(env, output, scripts, target, part):
                compiled.append(part)
                if part == 'vendor':
                    (target/'system'/vendor.relative_to('/')/'composer').mkdir(parents=True)
                    (target/'system'/vendor.relative_to('/')/'autoload.php.bin').touch()
                    (target/'system/elsewhere').mkdir()
            def prepare(whole, *, shared=True):
                output = Path(tempfile.mkdtemp(dir=root))
                env = {'PAYMENTER_TEST_FIXTURE': str(fixture)}
                with mock.patch.dict(os.environ, {'DOMAINS_TEST_VENDOR_OPCODES': str(kept)} if shared else {}, clear=True), \
                     mock.patch.object(test_workers, 'compile_opcodes', side_effect=compile_opcodes):
                    test_workers.prepare_opcodes(env, output, ROOT, whole=whole)
                return output, env
            output, env = prepare(False)
            self.assertEqual(compiled, ['vendor'])
            self.assertEqual(sorted(path.name for path in kept.iterdir()), [php_suite.VENDOR_BUILT, 'system'])
            self.assertEqual(sorted(path.name for path in (kept/'system').iterdir()), ['autoload.php.bin', 'composer'],
                             'Only the vendor tree is kept')
            link = output/'opcodes/system'/vendor.relative_to('/')
            self.assertEqual((link.readlink(), env['DOMAINS_TEST_OPCODES']), (kept/'system', str(output/'opcodes')))
            self.assertTrue((link/'autoload.php.bin').is_file())
            output, env = prepare(True)
            self.assertEqual((output/'opcodes/system'/vendor.relative_to('/')).readlink(), kept/'system')
            self.assertEqual(compiled, ['vendor', 'app'], 'A kept build is not compiled again')
            (fixture/'vendor').unlink()
            (fixture/'vendor').mkdir()
            self.assertNotIn('DOMAINS_TEST_OPCODES', prepare(False)[1], 'A copied vendor tree has other paths')
            prepare(True)
            prepare(True, shared=False)
            self.assertEqual(compiled, ['vendor', 'app', '', ''])


if __name__ == '__main__':
    unittest.main()
