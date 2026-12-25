# MIT, Copyright (c) 2026 Autonomic Engineering.
"""Read the one file that pins this repository's Paymenter release, paymenter.version.

The file holds one KEY=VALUE line per fact. Shell reads a value with `sed -n 's/^KEY=//p'` or by sourcing the file,
GitHub Actions by sourcing it, PHP with parse_ini_file(), and Python with read() below:
  PAYMENTER_VERSION         the release tag
  PAYMENTER_COMMIT          the release commit
  PAYMENTER_SOURCE_SHA256   SHA-256 of the commit's uncompressed codeload source tar
  PAYMENTER_LOCK_SHA256     SHA-256 of that source's composer.lock
  PAYMENTER_RELEASE_SHA256  SHA-256 of the official release asset paymenter.tar.gz
To move the pin, edit that file.
"""
from pathlib import Path
import re

ROOT = Path(__file__).resolve().parents[1]
PIN = ROOT/'paymenter.version'
FORMATS = {'PAYMENTER_VERSION': r'v\d+\.\d+\.\d+', 'PAYMENTER_COMMIT': r'[0-9a-f]{40}',
           'PAYMENTER_SOURCE_SHA256': r'[0-9a-f]{64}', 'PAYMENTER_LOCK_SHA256': r'[0-9a-f]{64}',
           'PAYMENTER_RELEASE_SHA256': r'[0-9a-f]{64}'}


def read(path=PIN):
    """Return the pin as {KEY: value}, refusing a missing, repeated, unknown or malformed line."""
    return parse(Path(path).read_text(), path)


def parse(text, path='paymenter.version'):
    pin = {}
    for number, line in enumerate(text.splitlines(), 1):
        key, equals, value = line.partition('=')
        if not equals or key not in FORMATS or key in pin or not re.fullmatch(FORMATS[key], value):
            raise ValueError(f'{path}:{number}: write each of {", ".join(FORMATS)} once as KEY=VALUE, not {line!r}.')
        pin[key] = value
    if missing := [key for key in FORMATS if key not in pin]:
        raise ValueError(f'{path}: add {", ".join(missing)}.')
    return pin
