# MIT, Copyright (c) 2026 Autonomic Engineering.
"""A Domains directory holds at most 40 PHP files of its own; subdirectories count separately.

Split a folder that fills up by responsibility and add the new folder to docs/design/layout.md. Raising the limit
or listing an exception to make this test pass is a review block.
"""
from pathlib import Path
import unittest

ROOT = Path(__file__).resolve().parents[1]
LIMIT = 40


def counts():
    found = {}
    for path in (ROOT/'Domains').rglob('*.php'):
        directory = str(path.parent.relative_to(ROOT))
        found[directory] = found.get(directory, 0)+1
    return found


class DirectorySizes(unittest.TestCase):
    def test_no_directory_grows_past_its_limit(self):
        over = [f'{d}: {n} PHP files, limit {LIMIT}' for d, n in sorted(counts().items()) if n > LIMIT]
        self.assertEqual([], over, 'Split these folders by responsibility (docs/design/layout.md):\n' + '\n'.join(over))


if __name__ == '__main__':
    unittest.main()
