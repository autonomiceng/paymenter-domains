# MIT, Copyright (c) 2026 Autonomic Engineering. No Docker calls: MariaDB schema harness refusal regressions.
from collections import Counter
import contextlib
import importlib.util
import io
import json
from pathlib import Path
import subprocess
import tempfile
import unittest
from unittest import mock

import test_schema_mariadb as schema_harness
import mariadb_server
spec = importlib.util.spec_from_file_location('domains_runner', schema_harness.ROOT/'scripts/test.py')
runner = importlib.util.module_from_spec(spec); spec.loader.exec_module(runner)


class MariaGuardTests(unittest.TestCase):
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


if __name__ == '__main__':
    unittest.main()
