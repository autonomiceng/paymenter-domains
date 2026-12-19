"""Verify reuse and cleanup of the runner's extracted PHP suite image."""
# MIT, Copyright (c) 2026 Autonomic Engineering.
import hashlib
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


if __name__ == '__main__':
    unittest.main()
