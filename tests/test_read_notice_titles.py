# MIT, Copyright (c) 2026 Autonomic Engineering.
"""Domain page notices that ReadNotices clears are sent with its title constants, so a reworded title still clears.

A literal title in these senders must be an event notice that never clears (EVENTS). Add a new event here;
give a new condition notice a ReadNotices constant instead.
"""
import re
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
SENDERS = ('Domains/Jobs/SyncDomainRecords.php', 'Domains/Renewal/Cycle/RenewalOwnership.php')
EVENTS = {'Sync stopped', 'Sync not started', 'Domain synced', 'Domain records changed'}
TITLE = re.compile(r'''(?:->notice|->bell|StaffAlert::send)\(\s*(ReadNotices::(\w+)|'[^']*'|"[^"]*"|\$\w+)\s*,''')


def titles(sources):
    constants, literals = set(), set()
    for source in sources:
        for whole, constant in TITLE.findall(source):
            if constant:
                constants.add(constant)
            elif not whole.startswith('$'):
                literals.add(whole[1:-1])
    return constants, literals


class ReadNoticeTitles(unittest.TestCase):
    def test_senders_use_constants(self):
        source = (ROOT/'Domains/Holding/Observation/ReadNotices.php').read_text()
        cleared = set(re.findall(r'const (\w+)=["\']', source))
        constants, literals = titles((ROOT/path).read_text() for path in SENDERS)
        self.assertEqual(set(), literals-EVENTS, 'condition notice sent with a literal title')
        self.assertEqual(cleared, constants, 'each ReadNotices title has a sender using its constant')


if __name__ == '__main__':
    unittest.main()
