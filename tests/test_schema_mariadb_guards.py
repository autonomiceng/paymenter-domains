# MIT, Copyright (c) 2026 Autonomic Engineering. No Docker calls: MariaDB schema harness refusal regressions.
import ast
from collections import Counter
import contextlib
import importlib.util
import io
import itertools
import json
import os
import signal
from pathlib import Path
import stat
import subprocess
import sys
import tempfile
import unittest
from unittest import mock

import test_schema_mariadb as schema_harness
import mariadb_server
spec = importlib.util.spec_from_file_location('domains_runner', schema_harness.ROOT/'scripts/test.py')
runner = importlib.util.module_from_spec(spec); spec.loader.exec_module(runner)


class MariaGuardTests(unittest.TestCase):
    def test_remote_fixtures_use_reserved_test_namespace(self):
        tree = ast.parse(Path(__file__).read_text())
        hosts = Counter(node.value for node in ast.walk(tree)
                        if isinstance(node, ast.Constant) and isinstance(node.value, str)
                        and node.value.startswith(('tcp://' + 'remote.', 'ssh://' + 'remote.')))
        # Covers both host refusals together.
        self.assertEqual(hosts, Counter({'tcp://' + 'remote.test': 2}))

    def environment(self, directory, **extra):
        return dict(TMPDIR=directory, PATH='/usr/bin:/bin', CONVERSION_MARIADB_PHP='/synthetic/php',
                    PAYMENTER_TEST_APP='/synthetic/app', **extra)

    def test_restores_handlers_after_skip_failure_and_receipt_error(self):
        for outcome in ['skip', 'failure', 'receipt_error', 'setup_error', 'owner_error', 'handler_setup_error']:
            with self.subTest(outcome=outcome), tempfile.TemporaryDirectory() as directory:
                handlers = {sig: signal.getsignal(sig) for sig in [signal.SIGTERM, signal.SIGINT]}
                sentinels = {sig: lambda *args: None for sig in handlers}
                for sig, handler in sentinels.items(): signal.signal(sig, handler)
                try:
                    environment = self.environment(directory, DOCKER_HOST='tcp://remote.test')
                    if outcome == 'setup_error': environment['TMPDIR'] = 'relative'
                    original_signal = signal.signal
                    installs = 0
                    def install(sig, handler):
                        nonlocal installs
                        if callable(handler) and handler not in sentinels.values():
                            installs += 1
                            if installs == 2: raise OSError('handler setup failed')
                        return original_signal(sig, handler)
                    with mock.patch.dict(os.environ, environment, clear=True), \
                         mock.patch.object(schema_harness.shutil, 'which', return_value=None if outcome in ['skip', 'receipt_error'] else '/docker'), \
                         mock.patch.object(Path, 'write_text', side_effect=OSError('receipt failed')) if outcome == 'receipt_error' else contextlib.nullcontext(), \
                         mock.patch.object(schema_harness.mariadb_server.secrets, 'token_hex', side_effect=OSError('owner failed')) if outcome == 'owner_error' else contextlib.nullcontext(), \
                         mock.patch.object(signal, 'signal', side_effect=install) if outcome == 'handler_setup_error' else contextlib.nullcontext(), \
                         contextlib.redirect_stdout(io.StringIO()):
                        if outcome == 'skip': self.assertIn('skipped', schema_harness.run())
                        else:
                            with self.assertRaises((RuntimeError, OSError, ValueError)): schema_harness.run()
                    for sig, handler in sentinels.items(): self.assertIs(signal.getsignal(sig), handler)
                finally:
                    for sig, handler in handlers.items(): signal.signal(sig, handler)

    def test_schema_fixture_gets_only_its_own_database_and_paths(self):
        with mock.patch.dict(os.environ, {'DB_URL': 'mysql://operator:synthetic@localhost/host_database?unix_socket=/host/mysql.sock',
                                          'DB_DATABASE': 'host_database', 'DB_SOCKET': '/host/mysql.sock', 'PHPRC': '/host/php.ini'}):
            env = schema_harness.php_environment(Path('/owned/scratch'), '/owned/app', '/owned/socket', 'owned_database', 'synthetic', 'p_')
        self.assertNotIn('DB_URL', env)
        self.assertEqual(env['DB_SOCKET'], '/owned/socket')
        self.assertEqual(env['DB_DATABASE'], 'owned_database')
        self.assertEqual(env['SCHEMA_PREFIX'], 'p_')
        self.assertEqual((env['PHPRC'], env['HOME']), ('', '/owned/scratch/home'))

    def test_caller_home_and_docker_config_never_reach_docker(self):
        with tempfile.TemporaryDirectory() as directory:
            daemon = Path(directory)/'docker.sock'
            daemon.touch()
            caller = self.environment(directory, DOCKER_HOST='unix://'+str(daemon), DOCKER_CONTEXT='caller-context',
                                      DOCKER_CONFIG='/caller/docker', HOME='/caller/home', XDG_RUNTIME_DIR='/caller/run')
            seen = []
            def docker(argv, *, env=None, **options):
                seen.append(dict(os.environ) if env is None else env)
                if argv[1] == 'context':
                    return subprocess.CompletedProcess(argv, 0, json.dumps([{'Endpoints': {'docker': {'Host': caller['DOCKER_HOST']}}}]).encode(), b'')
                return subprocess.CompletedProcess(argv, 1, b'', b'')
            with mock.patch.dict(os.environ, caller, clear=True), mock.patch('stat.S_ISSOCK', return_value=True), \
                 mock.patch.object(schema_harness.shutil, 'which', return_value='/usr/bin/docker'), \
                 mock.patch.object(schema_harness.subprocess, 'run', side_effect=docker), contextlib.redirect_stdout(io.StringIO()):
                self.assertIn('skipped', schema_harness.run())
        self.assertTrue(seen)
        for env in seen:
            self.assertEqual({name: value for name, value in env.items() if 'caller' in value}, {})
            self.assertEqual(env['DOCKER_HOST'], caller['DOCKER_HOST'])

    def test_unset_docker_host_skips_instead_of_using_a_default_socket(self):
        real_stat = os.stat
        def default_socket(path, *args, **options):
            if str(path) == '/var/run/docker.sock':
                return os.stat_result((stat.S_IFSOCK | 0o660, 0, 0, 1, 0, 0, 0, 0, 0, 0))
            return real_stat(path, *args, **options)
        with tempfile.TemporaryDirectory() as directory, mock.patch.dict(os.environ, self.environment(directory), clear=True), \
             mock.patch.object(schema_harness.shutil, 'which', return_value='/usr/bin/docker'), \
             mock.patch.object(schema_harness.os, 'stat', side_effect=default_socket), \
             mock.patch.object(schema_harness.subprocess, 'run', return_value=subprocess.CompletedProcess([], 1, b'', b'')) as called, \
             contextlib.redirect_stdout(io.StringIO()):
            self.assertIn('skipped', schema_harness.run())
        called.assert_not_called()

    def test_a_scratch_root_too_long_for_the_socket_is_refused_before_any_container(self):
        # PHP could not reach a socket path over 107 bytes, which failed only after the app copy and container start.
        with tempfile.TemporaryDirectory() as directory:
            daemon = Path(directory)/'docker.sock'; daemon.touch()
            scratch = Path(directory)/('scratch-'+'x'*60); scratch.mkdir()
            calls = []
            def docker(argv, **options):
                calls.append(argv[1])
                return subprocess.CompletedProcess(argv, 0, json.dumps([{'Id': 'sha256:synthetic'}]).encode(), b'')
            with mock.patch.dict(os.environ, self.environment(str(scratch), DOCKER_HOST='unix://'+str(daemon)), clear=True), \
                 mock.patch('stat.S_ISSOCK', return_value=True), mock.patch.object(schema_harness.shutil, 'which', return_value='/bin/sh'), \
                 mock.patch.object(schema_harness.subprocess, 'run', side_effect=docker), contextlib.redirect_stdout(io.StringIO()), \
                 self.assertRaisesRegex(ValueError, 'over 107 bytes: set TMPDIR to a shorter scratch root'):
                schema_harness.run()
        self.assertEqual(calls, ['image'])

    def shared_server_run(self, tests, during, *, stop=None):
        """Run TESTS through the runner on fake shared servers. DURING(server, test) acts while a file runs; each file
        prints its name and passes when it was told the server in use; a server's stop() returns STOP."""
        servers = []
        class Server:
            def __init__(self, command, docker, env, sock):
                self.sock, self.name, self.found, self.dead, self.stopped = sock, 'dom-schema-fake', Counter(), False, 0
                servers.append(self)
            def held(self): return {'sock': str(self.sock)}
            def start(self, image_id, level): self.started = (image_id, level)
            def inventory(self):
                if self.dead: raise RuntimeError('Shared MariaDB inventory failed: the container is not running')
                return Counter(self.found)
            def stop(self): self.stopped += 1; return stop
        def execute(argv, *, env, **options):
            during(servers[-1], argv[-1])
            told = json.loads(Path(env[mariadb_server.SHARED]).read_text()) == servers[-1].held()
            return argv[-1].encode(), b'', 0 if told else 3, False
        temp = tempfile.TemporaryDirectory(); self.addCleanup(temp.cleanup)
        root = Path(temp.name); (root/'Domains').mkdir(); output = root/'output'; output.mkdir()
        with mock.patch.object(runner, 'ROOT', root), mock.patch.object(runner, 'execute', side_effect=execute), \
             mock.patch.object(mariadb_server, 'Server', Server), mock.patch.object(mariadb_server.shutil, 'which', return_value='/docker'), \
             mock.patch.object(mariadb_server.subprocess, 'run', return_value=subprocess.CompletedProcess([], 0, b'[{"Id": "sha256:pinned"}]', b'')), \
             contextlib.redirect_stdout(io.StringIO()), contextlib.redirect_stderr(io.StringIO()):
            code = runner.run([('mariadb', [test]) for test in tests], {'DOCKER_HOST': 'unix:///docker.sock'}, output, ['mariadb'], {})
        self.assertFalse((output/'mariadb').exists())
        return code, json.loads((output/'receipt.json').read_text()), output, servers

    def test_a_file_that_leaves_anything_on_the_shared_server_fails_by_name_and_the_next_gets_a_fresh_one(self):
        def leave(server, test):
            if test == 'tests/test_leaves_mariadb.py':
                server.found.update(['database\tschema_proof_0', 'connection\troot@localhost schema_proof_0'])
        code, receipt, output, servers = self.shared_server_run(['tests/test_leaves_mariadb.py', 'tests/test_clean_mariadb.py'], leave)
        self.assertEqual((code, [row['exit'] for row in receipt['results']]), (1, [1, 0]))
        left = (output/'000.stderr.txt').read_text()
        for named in ('tests/test_leaves_mariadb.py', 'database\tschema_proof_0', 'connection\troot@localhost schema_proof_0'):
            self.assertIn(named, left)
        self.assertEqual([(server.started, server.stopped) for server in servers], [(('sha256:pinned', 'REPEATABLE-READ'), 1)]*2)

    def test_a_shared_server_failure_keeps_the_file_result_and_ends_the_run(self):
        def die(server, test): server.dead = test == 'tests/test_first_mariadb.py'
        code, receipt, output, _ = self.shared_server_run(['tests/test_first_mariadb.py', 'tests/test_second_mariadb.py'], die)
        first, = receipt['results']
        self.assertEqual((code, receipt['runner_error'], [row['argv'][-1] for row in receipt['not_run']]), (1, 'RuntimeError', ['tests/test_second_mariadb.py']))
        self.assertEqual((first['exit'], first['cancelled'], first['timed_out']), (0, False, False))
        self.assertEqual((output/'000.stdout.txt').read_text(), 'tests/test_first_mariadb.py')
        self.assertIn('the container is not running', first['command_error'])
        # A container Docker does not remove fails a run whose files all passed, and names the container.
        code, receipt, _, _ = self.shared_server_run(['tests/test_first_mariadb.py'], lambda server, test: None, stop=False)
        self.assertEqual((code, receipt['complete'], [row['exit'] for row in receipt['results']]), (1, False, [0]))
        self.assertIn('dom-schema-fake was not removed', receipt['runner_error_detail'])

    def test_schema_remote_host_refuses_without_any_docker_call(self):
        with tempfile.TemporaryDirectory() as directory, mock.patch.dict(os.environ, self.environment(directory, DOCKER_HOST='tcp://remote.test'), clear=True), \
             mock.patch.object(schema_harness.shutil, 'which', return_value='/usr/bin/docker'), mock.patch.object(schema_harness.subprocess, 'run') as called, contextlib.redirect_stdout(io.StringIO()):
            with self.assertRaisesRegex(ValueError, 'local Unix-socket'):
                schema_harness.run()
            called.assert_not_called()


if __name__ == '__main__':
    unittest.main()
