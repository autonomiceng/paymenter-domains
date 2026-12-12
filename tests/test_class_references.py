"""Check the repository and exercise missing imports and callers on a small source tree."""
# MIT, Copyright (c) 2026 Autonomic Engineering.
import os
from pathlib import Path
import subprocess
import tempfile

ROOT = Path(__file__).resolve().parents[1]


def check(directory):
    return subprocess.run([ROOT/'scripts/php-test', ROOT/'scripts/class-references.php',
                           os.environ['PAYMENTER_TEST_FIXTURE'], ROOT/'.cache/ae-pair/extension/AeStripe'],
                          cwd=directory, text=True, capture_output=True, timeout=45)


with tempfile.TemporaryDirectory() as directory:
    root = Path(directory)
    (root/'Domains').mkdir()
    (root/'tests').mkdir()
    (root/'Domains/Writer.php').write_text(r'''<?php
namespace Staff;
use Old\{Unused, Writer as Previous};
use function Helpers\read;
#[Audit]
class Writer {
    public function save(Record $row): Result {
        try { Proof::check($row); return new namespace\Receipt; }
        catch (Failure $error) { throw $error; }
    }
}
''')
    (root/'tests/caller.php').write_text(r'''<?php
use Staff\Writer;
if (new Writer instanceof Writable) { echo Previous\Writer::class; }
''')
    result = check(root)
    assert result.returncode == 1, result.stdout + result.stderr
    for line, names in {3: ['Old\\Unused', 'Old\\Writer'], 5: ['Staff\\Audit'],
                        7: ['Staff\\Record', 'Staff\\Result'], 8: ['Staff\\Proof', 'Staff\\Receipt'],
                        9: ['Staff\\Failure']}.items():
        for name in names:
            assert f'Domains/Writer.php:{line}: {name}' in result.stderr, result.stderr
    for name in ['Writable', 'Previous\\Writer']:
        assert f'tests/caller.php:3: {name}' in result.stderr, result.stderr
    assert 'Helpers' not in result.stderr and 'Staff\\Writer' not in result.stderr, result.stderr

result = check(ROOT)
assert result.returncode == 0, result.stdout + result.stderr
print(result.stdout, end='')
