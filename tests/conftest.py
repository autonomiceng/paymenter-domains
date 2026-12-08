# MIT, Copyright (c) 2026 Autonomic Engineering.
"""pytest is not a test entry point: scripts/test.py applies each test's sandbox, fixtures and limits."""
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


def pytest_configure(config):
    import pytest
    # One fixed answer: pytest's own selection need not be a set the runner can run together, or relative to the root.
    pytest.exit(f'Tests run only through the test runner, which applies their sandbox and fixtures. From {ROOT}, run '
                'python3 scripts/test.py, or python3 scripts/test.py --only tests/<file> for one file.', returncode=2)
