# MIT, Copyright (c) 2026 Autonomic Engineering.
"""Domain page notices that ReadNotices clears are sent with its title constants, so a reworded title still clears.

A sender that switches to a literal title leaves its constant unused here, so the test fails. Event notices that
never clear may use any title.
"""
import re
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
SENDERS = ('Domains/Jobs/SyncDomainRecords.php', 'Domains/Renewal/Cycle/RenewalOwnership.php')
TITLE = re.compile(r'(?:->notice|->bell|StaffAlert::send)\(\s*ReadNotices::(\w+)\s*,')


class ReadNoticeTitles(unittest.TestCase):
    def test_senders_use_constants(self):
        source = (ROOT/'Domains/Holding/Observation/ReadNotices.php').read_text()
        cleared = set(re.findall(r'const (\w+)=["\']', source))
        constants = {name for path in SENDERS for name in TITLE.findall((ROOT/path).read_text())}
        self.assertEqual(cleared, constants, 'each ReadNotices title needs a sender that uses its constant')


if __name__ == '__main__':
    unittest.main()
