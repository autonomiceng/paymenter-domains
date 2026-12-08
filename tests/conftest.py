# MIT, Copyright (c) 2026 Autonomic Engineering.
"""pytest is not a test entry point: scripts/test.py applies each test's sandbox, fixtures and limits."""
import importlib.util
from pathlib import Path
import sys

ROOT = Path(__file__).resolve().parents[1]


def pytest_configure(config):
    import pytest
    sys.path.insert(0, str(ROOT/'scripts'))
    spec = importlib.util.spec_from_file_location('pytest_entry_runner', ROOT/'scripts/test.py')
    runner = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(runner)
    registered = {path for paths in runner.manifest().values() for path in paths}
    # Registered test files are named exactly; a directory, an unregistered path or no selection runs the default suites.
    tests = [str(path.relative_to(ROOT)) if path.is_relative_to(ROOT) else '' for path in
             (Path(config.invocation_params.dir, arg.split('::')[0]).resolve() for arg in config.args)]
    command = 'python3 scripts/test.py'+(' --only '+' '.join(dict.fromkeys(tests)) if tests and set(tests) <= registered else '')
    pytest.exit('Tests run only through the test runner, which applies their sandbox and fixtures. Run: '+command, returncode=2)
