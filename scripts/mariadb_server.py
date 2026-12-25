"""A disposable MariaDB server for the MariaDB suite: one for a whole runner run, shared by its files one after another,
or one for a test file run alone."""
# MIT, Copyright (c) 2026 Autonomic Engineering.
from collections import Counter
from contextlib import contextmanager
import json
import os
from pathlib import Path
import re
import secrets
import shutil
import subprocess
import time

# mariadb:11.4.5 by its registry digest; another local image under the same tag is refused, and nothing is pulled.
IMAGE = 'mariadb@sha256:49117dcc565cf51aa57ac5fca59ab31213402ff0eae6ffc13c46a37b938f7e4b'
LABEL = 'domains-schema-rehearsal'
# Where the runner tells its files which server they share.
SHARED = 'DOMAINS_MARIADB_SERVER'
# What a file could leave on a shared server for the next one: databases, users and connections other than this query's.
INVENTORY = """SELECT 'database', SCHEMA_NAME FROM information_schema.SCHEMATA
UNION ALL SELECT 'user', CONCAT(User, '@', Host) FROM mysql.user
UNION ALL SELECT 'connection', CONCAT(USER, '@', HOST, ' ', COALESCE(DB, '-'))
FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID();"""


def sealed_environment(scratch, **names):
    """The whole environment of a Docker or PHP command: fixed locale, tool path and private home and temp roots in
    SCRATCH, plus NAMES. Nothing comes from the caller, so host config, credentials or PHP settings cannot reach it."""
    return dict(PATH='/usr/bin:/bin', LANG='C.UTF-8', LC_ALL='C.UTF-8', TZ='UTC', HOME=str(scratch/'home'),
                TMPDIR=str(scratch/'tmp'), **names)


def isolation(environ):
    level = {'0': 'REPEATABLE-READ', '1': 'READ-COMMITTED'}.get(environ.get('DOMAINS_MARIADB_READ_COMMITTED', '0'))
    if level is None:
        raise ValueError('DOMAINS_MARIADB_READ_COMMITTED must be 0 or 1.')
    return level


class Server:
    """A MariaDB container on tmpfs with no network, reached only through the socket it makes in SOCK. COMMAND(role,
    argv, *, data, timeout, check) runs its Docker commands with the DOCKER client in ENV, a sealed environment that
    holds the admitted DOCKER_HOST. OWNER, ID and PASSWORD name a server another process started."""

    def __init__(self, command, docker, env, sock, *, owner=None, id=None, password=None):
        self.command, self.docker, self.env, self.sock, self.id = command, docker, env, Path(sock), id
        self.owner, self.password = owner or secrets.token_hex(16), password or secrets.token_hex(24)
        self.name, self.socket, self.attempted = 'dom-schema-'+self.owner[:12], self.sock/'mysqld.sock', False
        # PHP reaches MariaDB through this socket, and the kernel caps a Unix socket path at 107 bytes.
        if len(os.fsencode(self.socket)) > 107:
            raise ValueError(f'MariaDB socket path {self.socket} is over 107 bytes: set TMPDIR to a shorter scratch root.')
        env.update(MARIADB_ROOT_PASSWORD=self.password, MYSQL_PWD=self.password)

    def held(self):
        return {'sock': str(self.sock), 'owner': self.owner, 'id': self.id, 'password': self.password}

    def sql(self, role, statements, **options):
        return self.command(role, [self.docker, 'exec', '-i', '-e', 'MYSQL_PWD', self.id, 'mariadb', '--user=root',
                                   '--socket=/run/mysqld/mysqld.sock', '--batch', '--skip-column-names'],
                            data=statements.encode(), **options)

    def start(self, image_id, level):
        self.sock.mkdir(mode=0o777); self.sock.chmod(0o777)
        self.attempted = True
        # The data directory is on tmpfs, inside the memory limit. A 32 MiB redo log, not the default 96 MiB, leaves room
        # for a server that has served every file of a run.
        started = self.command('start', [self.docker, 'run', '--pull=never', '--rm', '-d', '--name', self.name,
            '--label', LABEL+'='+self.owner, '--network', 'none', '--memory=512m', '--cpus=1',
            '--tmpfs', '/var/lib/mysql', '-v', str(self.sock)+':/run/mysqld', '-e', 'MARIADB_ROOT_PASSWORD',
            '-e', 'MARIADB_INITDB_SKIP_TZINFO=1', image_id,
            '--skip-networking', '--socket=/run/mysqld/mysqld.sock', '--innodb-buffer-pool-size=64M',
            '--innodb-log-file-size=32M', '--transaction-isolation='+level, '--binlog-format=ROW'])
        if not re.fullmatch('[a-f0-9]{64}', container := started.stdout.decode().strip()):
            raise ValueError('Owned immutable container ID unavailable.')
        self.id = container
        ready_by = time.monotonic()+90
        while not (self.socket.exists() and (ready := self.sql('ready', 'SELECT 1;', check=False, timeout=10)).returncode == 0
                   and ready.stdout.strip() == b'1'):
            if time.monotonic() > ready_by:
                raise RuntimeError('MariaDB socket not ready.')
            time.sleep(0.1)
        if self.sql('isolation', 'SELECT @@tx_isolation;').stdout.decode().strip() != level:
            raise RuntimeError('MariaDB did not start at the requested isolation level.')

    def inventory(self):
        return Counter(self.sql('inventory', INVENTORY).stdout.decode().splitlines())

    def stop(self):
        """Stop the container, found by its label when its start ended before the ID came back. Whether Docker no longer
        has it, or None when there was none to stop."""
        if self.attempted and self.id is None:
            probe = subprocess.run([self.docker, 'container', 'inspect', self.name], env=self.env, capture_output=True, timeout=20)
            if probe.returncode == 0 and (info := json.loads(probe.stdout)[0]).get('Config', {}).get('Labels', {}).get(LABEL) == self.owner:
                self.id = info['Id']
        if not self.id:
            return None
        # The database is on tmpfs and dies with the container, so there is nothing to shut down cleanly.
        result = subprocess.run([self.docker, 'stop', '-t', '0', self.id], env=self.env, capture_output=True, timeout=30)
        removed_by = time.monotonic()+5
        while True:
            removed = subprocess.run([self.docker, 'container', 'inspect', self.id], env=self.env, capture_output=True, timeout=20)
            if removed.returncode != 0 or time.monotonic() > removed_by:
                return result.returncode == 0 and removed.returncode != 0
            time.sleep(0.2)


@contextmanager
def shared(env, output):
    """One server for every file of a MariaDB run, when ENV admits a Docker daemon that holds the pinned image. Each
    file creates and drops its own databases on it (see tests/test_schema_mariadb.py). Yields after(), which the runner
    calls once a file has run. Yields None when there is no server to share, and each file starts its own or skips. A
    server that Docker does not remove fails the run."""
    # Every server started, the one in use last; each earlier one was stopped before the next started.
    directory, servers = output/'mariadb', []
    if not env.get('DOCKER_HOST') or not (docker := shutil.which('docker')):
        yield None
        return
    for private in ('', 'home', 'tmp', 'docker'):
        (directory/private).mkdir(mode=0o700)
    docker_env = sealed_environment(directory, DOCKER_HOST=env['DOCKER_HOST'], DOCKER_CONFIG=str(directory/'docker'))

    def command(role, argv, *, data=None, timeout=120, check=True):
        result = subprocess.run(argv, env=docker_env, input=data, capture_output=True, timeout=timeout)
        if check and result.returncode:
            raise RuntimeError('Shared MariaDB '+role+' failed: '+result.stderr.decode(errors='replace').strip())
        return result

    def stop(server):
        if server.stop() is False:
            raise RuntimeError(f'Shared MariaDB container {server.name} was not removed; remove it: docker rm -f {server.name}')

    def start():
        servers.append(server := Server(command, docker, docker_env, directory/f'sock-{len(servers)}'))
        server.start(image_id, isolation(env))
        (directory/'server.json').write_text(json.dumps(server.held()))
        env[SHARED] = str(directory/'server.json')
        return server.inventory()

    try:
        if (image := command('image', [docker, 'image', 'inspect', IMAGE], timeout=20, check=False)).returncode:
            yield None
            return
        image_id = json.loads(image.stdout)[0]['Id']
        found = start()

        def after(test, code, stderr):
            """TEST's exit CODE and STDERR as the run records them: failed and naming what it left on the server, which
            is then replaced for the next file. Then the server's own failure or None: the runner keeps the file's
            result with it and stops the run."""
            nonlocal found
            try:
                if leftovers := sorted((servers[-1].inventory()-found).elements()):
                    code, stderr = code or 1, stderr+f"\n{test} left on the shared MariaDB server: {', '.join(leftovers)}\n".encode()
                    stop(servers[-1])
                    found = start()
            except Exception as error:
                return code, stderr, error
            return code, stderr, None
        yield after
    finally:
        env.pop(SHARED, None)
        try:
            if servers:
                stop(servers[-1])
        finally:
            shutil.rmtree(directory)
