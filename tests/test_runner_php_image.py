"""Verify reuse and cleanup of the runner's extracted PHP suite image and what runs keep of the vendor tree."""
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

    def test_vendor_opcodes_and_digests_are_kept_only_from_finished_writes_of_an_unchanged_dependency(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            vendor = root/'release/vendor'
            vendor.mkdir(parents=True)
            cache = root/'cache/domains-php-suite'
            def run(image, *, built=True, digests=None, unchanged=True, receipt=True):
                output = Path(tempfile.mkdtemp(dir=root))
                env, mounts = {}, {}
                with php_suite.kept_vendor(image, ROOT, vendor, output, env, mounts):
                    opcodes = Path(env['DOMAINS_TEST_VENDOR_OPCODES'])
                    if opcodes == output/'vendor-opcodes':
                        (opcodes/'system').mkdir()
                        (opcodes/'system/autoload.php.bin').write_text(image)
                        if built:
                            (opcodes/php_suite.VENDOR_BUILT).touch()
                    if digests:
                        (output/php_suite.VENDOR_DIGESTS).write_text(digests)
                    if receipt:
                        (output/'receipt.json').write_text(json.dumps({'dependency_unchanged': unchanged}))
                self.assertEqual(sorted(path.name for path in output.iterdir()), ['receipt.json'] if receipt else [],
                                 'What a run made is kept or removed')
                return opcodes, Path(env['DOMAINS_TEST_VENDOR_DIGESTS']), mounts
            with mock.patch.dict(os.environ, XDG_CACHE_HOME=str(root/'cache')):
                for refused, kinds in (({'built': False}, ['digests']), ({'unchanged': False}, []), ({'receipt': False}, [])):
                    run('sha256:first', digests='refused', **refused)
                    self.assertEqual([path.name.split('-')[0] for path in cache.iterdir() if path.name != 'lock'], kinds, refused)
                    for kept in cache.glob('digests-*'):
                        kept.unlink()
                run('sha256:first', digests='one')
                opcodes, digests = cache.glob('opcodes-*'), cache.glob('digests-*')
                (opcodes,), (digests,) = opcodes, digests
                stale = [cache/'opcodes-stale', cache/'digests-stale']
                stale[0].mkdir()
                stale[1].touch()
                for path in (*stale, opcodes, digests):
                    os.utime(path, (0, 0))
                self.assertEqual(run('sha256:first'), (opcodes, digests, {opcodes: opcodes, digests: digests}))
                self.assertEqual(((opcodes/'system/autoload.php.bin').read_text(), digests.read_text()), ('sha256:first', 'one'))
                self.assertEqual(run('sha256:first', digests='two')[0], opcodes, 'An opcode key keeps its first build')
                self.assertEqual(digests.read_text(), 'two', 'Newer digests replace kept ones')
                second, _, mounts = run('sha256:second')
                self.assertEqual((second.parent, mounts), (root/second.parent.name, {digests: digests}),
                                 'Another image compiles its own')
                self.assertEqual([path.exists() for path in stale], [False, False], 'What no run used for a day is removed')
                self.assertEqual(len(list(cache.glob('opcodes-*'))), 2, 'What a run used since stays')
                env = {}
                with self.assertRaises(RuntimeError), php_suite.kept_vendor('sha256:third', ROOT, vendor, root, env, {}):
                    (Path(env['DOMAINS_TEST_VENDOR_OPCODES'])/php_suite.VENDOR_BUILT).touch()
                    (root/php_suite.VENDOR_DIGESTS).write_text('three')
                    raise RuntimeError('run failed')
                self.assertEqual([(root/name).exists() for name in ('vendor-opcodes', php_suite.VENDOR_DIGESTS)], [False, False])
                self.assertEqual((len(list(cache.glob('opcodes-*'))), digests.read_text()), (2, 'two'))

    def test_named_runs_read_the_shared_vendor_tree_from_kept_opcodes_and_complete_runs_compile_their_own(self):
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
            self.assertEqual(prepare(False)[0].joinpath('opcodes/system', vendor.relative_to('/')).readlink(), kept/'system')
            self.assertEqual(compiled, ['vendor'], 'A kept build is not compiled again')
            output, env = prepare(True)
            self.assertFalse((output/'opcodes/system').exists(), 'A complete run never links a kept build')
            self.assertEqual((compiled, env['DOMAINS_TEST_OPCODES']), (['vendor', ''], str(output/'opcodes')),
                             'A complete run compiles the dependency from its own tree')
            (fixture/'vendor').unlink()
            (fixture/'vendor').mkdir()
            self.assertNotIn('DOMAINS_TEST_OPCODES', prepare(False)[1], 'A copied vendor tree has other paths')
            prepare(True, shared=False)
            self.assertEqual(compiled, ['vendor', '', ''])


if __name__ == '__main__':
    unittest.main()
