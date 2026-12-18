# MIT, Copyright (c) 2026 Autonomic Engineering.
"""Domain page notices that ReadNotices clears are sent with its title constants, so a reworded title still clears.

Every sender call is checked: one that writes a cleared title as a literal fails, even when another call still uses the
constant, and each constant needs a sender. Event notices that never clear may use any other title.
"""
import re
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
SENDERS = ('Domains/Jobs/SyncDomainRecords.php', 'Domains/Renewal/Cycle/RenewalOwnership.php')
CALL = re.compile(r'(?:->notice|->bell|StaffAlert::send)\(\s*(?:ReadNotices::(\w+)|\'([^\']*)\'|"([^"]*)")\s*,')


def titles():
    source = (ROOT/'Domains/Holding/Observation/ReadNotices.php').read_text()
    return {value or other: name for name, value, other in re.findall(r'const (\w+)=(?:"([^"]*)"|\'([^\']*)\')', source)}


def problems(cleared, sources):
    """Each literal call whose title ReadNotices clears, then each constant no call uses."""
    used, literal = set(), []
    for path, text in sources.items():
        for match in CALL.finditer(text):
            constant, title = match[1], match[2] or match[3]
            used.add(constant)
            if title in cleared:
                literal.append(f'{path}:{text.count(chr(10), 0, match.start()) + 1} sends {title!r}; use ReadNotices::{cleared[title]}')
    return literal + [f'ReadNotices::{name} has no sender' for name in sorted(set(cleared.values()) - used)]


class ReadNoticeTitles(unittest.TestCase):
    def setUp(self):
        self.cleared = titles()
        self.sources = {path: (ROOT/path).read_text() for path in SENDERS}

    def test_senders_use_constants(self):
        self.assertEqual([], problems(self.cleared, self.sources))

    def test_one_literal_among_constant_uses_fails(self):
        # RECORDS_PARTIAL has two senders; replacing one with its words must fail though the other keeps the constant.
        path = 'Domains/Jobs/SyncDomainRecords.php'
        text = self.sources[path].replace('ReadNotices::RECORDS_PARTIAL', '"Couldn\'t read all records"', 1)
        self.assertEqual(2, self.sources[path].count('notice(ReadNotices::RECORDS_PARTIAL,'))
        found = problems(self.cleared, {**self.sources, path: text})
        self.assertEqual(1, len(found), found)
        self.assertIn("sends \"Couldn't read all records\"; use ReadNotices::RECORDS_PARTIAL", found[0])


if __name__ == '__main__':
    unittest.main()
