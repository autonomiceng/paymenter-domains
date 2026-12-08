# MIT, Copyright (c) 2026 Autonomic Engineering.
"""pytest is not a test entry point: scripts/test.py applies each test's sandbox, fixtures and limits."""


def pytest_configure(config):
    import pytest
    tests = ' '.join(config.args) or 'TEST_PATH'
    pytest.exit('Tests run only through the test runner, which applies their sandbox and fixtures. Run: '
                'python3 scripts/test.py --only '+tests, returncode=2)
