#!/usr/bin/env python3
"""Opt-in socket-only fresh/retained native schema proof; no registrar calls."""
# MIT, Copyright (c) 2026 Autonomic Engineering.
import json
import os
from pathlib import Path
import shutil
import signal
import stat
import subprocess
import sys
import tempfile
import time
import zipfile

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT/'scripts'))
import mariadb_server
from mariadb_server import IMAGE, sealed_environment
import native
import php_suite


def php_environment(scratch, app, socket, database, password, prefix):
    return sealed_environment(scratch, PHPRC='', PHP_INI_SCAN_DIR='', APP_ENV='testing',
        APP_KEY='base64:dHR0dHR0dHR0dHR0dHR0dHR0dHR0dHR0dHR0dHR0dHQ=', APP_URL='http://schema.invalid',
        DB_CONNECTION='mysql', DB_DATABASE=database, DB_USERNAME='root', DB_PASSWORD=password, DB_SOCKET=str(socket),
        SCHEMA_PREFIX=prefix, DB_COLLATION='utf8mb4_unicode_ci', CACHE_STORE='array', QUEUE_CONNECTION='sync',
        SESSION_DRIVER='array', MAIL_MAILER='array', TELEMETRY_ENABLED='false', PAYMENTER_TEST_FIXTURE=str(app),
        CONVERSION_PHASE='schema')


def php_command(unshare, php, scratch, *fixture, vendor=''):
    writable = (scratch/'home', scratch/'tmp', *fixture)
    return [unshare, '--user', '--map-root-user', '--net', '--mount', sys.executable, '-I', '-B',
        str(ROOT/'tests/Support/mariadb-client.py'), str(scratch/'client-root'), os.environ.get('DOMAINS_MARIADB_CLIENT_ROOT', ''),
        str(vendor), *map(str, writable), '--', str(php),
        '-d', 'allow_url_fopen=0', '-d', 'zend.exception_ignore_args=1', '-d',
        'disable_functions=curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client,stream_socket_server,socket_connect,socket_sendto,mail']


def worker_logs(work):
    # A sibling of the client mount, visible only to the supervisor.
    return work.with_name(work.name + '-logs')


def read_barrier(path):
    # The caller uses a direct child of the fixed per-prefix client mount.
    descriptor = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    with os.fdopen(descriptor, encoding='ascii') as marker:
        if not stat.S_ISREG(os.fstat(marker.fileno()).st_mode):
            raise ValueError('Expected a regular fixture barrier.')
        return marker.read(128)


# Schema work runs with and without a table prefix. Lock proofs use one: a query that forgot the prefix fails there,
# and the waits are the same either way.
BOTH_PREFIXES, PREFIXED = ('', 'p'), ('p',)


def run(*, exercise=None, prefixes=BOTH_PREFIXES):
    os.umask(0o077)
    scratch_root = Path(os.environ.get('TMPDIR', ''))
    if not scratch_root.is_absolute() or not scratch_root.is_dir():
        raise ValueError('Set TMPDIR to an existing private scratch root.')
    scratch = Path(tempfile.mkdtemp(prefix='domains-schema-mariadb-', dir=scratch_root.resolve()))
    receipt = {'complete': False, 'real_provider_calls': 0, 'image': IMAGE, 'commands': [], 'runs': []}
    began = time.monotonic()
    # The runner shares one server among the files of a run, and each drops the databases it creates; run alone, a file
    # starts its own.
    shared = os.environ.get(mariadb_server.SHARED)
    server = None
    databases = []
    docker_env = None
    docker = None
    original = None
    previous = {sig: signal.getsignal(sig) for sig in (signal.SIGINT, signal.SIGTERM)}

    def command(role, argv, *, env=None, data=None, timeout=120, check=True):
        started = time.monotonic()
        result = subprocess.run(argv, cwd=ROOT, env=env if env is not None else docker_env,
                                input=data, capture_output=True, timeout=timeout)
        index = len(receipt['commands'])
        (scratch/f'{index:03d}-{role}.stdout').write_bytes(result.stdout)
        (scratch/f'{index:03d}-{role}.stderr').write_bytes(result.stderr)
        receipt['commands'].append({'role': role, 'exit': result.returncode, 'seconds': time.monotonic()-started})
        if check and result.returncode:
            raise RuntimeError(role+' failed; inspect private command logs: '+str(scratch))
        return result

    def terminate(signum, frame):
        raise KeyboardInterrupt('Termination requested; cleaning owned container.')

    try:
        for sig in previous:
            signal.signal(sig, terminate)
        receipt['isolation'] = isolation = mariadb_server.isolation(os.environ)
        docker = shutil.which('docker')
        if not docker:
            receipt['skipped'] = 'Docker unavailable.'; return receipt
        # The runner admits one daemon, from DOCKER_HOST or the caller's Docker context, and passes it as DOCKER_HOST.
        daemon = os.environ.get('DOCKER_HOST')
        if not daemon:
            receipt['skipped'] = 'No admitted Docker daemon; run through scripts/test.py.'; return receipt
        if not daemon.startswith('unix://'):
            raise ValueError('Only a local Unix-socket Docker daemon is supported.')
        if not os.path.isabs(daemon.removeprefix('unix://')):
            raise ValueError('The admitted Docker socket path must be absolute.')
        try:
            admitted = stat.S_ISSOCK(os.stat(daemon.removeprefix('unix://')).st_mode)
        except OSError:
            admitted = False
        if not admitted:
            receipt['skipped'] = 'Admitted local Docker socket unavailable.'; return receipt
        receipt['docker_host'] = daemon
        for private in ('home', 'tmp', 'docker'):
            (scratch/private).mkdir(mode=0o700)
        # An empty client config: no caller context, credential helper, plugin or proxy setting reaches Docker.
        docker_env = sealed_environment(scratch, DOCKER_HOST=daemon, DOCKER_CONFIG=str(scratch/'docker'))
        image = None if shared else command('image', [docker, 'image', 'inspect', IMAGE], timeout=20, check=False)
        if image and image.returncode:
            receipt['skipped'] = 'Pinned MariaDB image or local Docker unavailable; no pull attempted. Start Docker and run: docker pull '+IMAGE; return receipt
        php = os.environ.get('CONVERSION_MARIADB_PHP')
        source = os.environ.get('PAYMENTER_TEST_APP')
        if not source:
            raise ValueError('MariaDB runs read the pinned Paymenter release from PAYMENTER_TEST_APP: '+php_suite.RELEASE_FIX+'.')
        php = shutil.which(php, path='/usr/bin:/bin') if php else None
        if not php:
            raise ValueError('Set CONVERSION_MARIADB_PHP to an executable host PHP with pdo_mysql.')
        php = Path(php).resolve(strict=True)
        unshare = shutil.which('unshare')
        if not unshare:
            raise ValueError('Network namespace isolation requires unshare.')
        server = mariadb_server.Server(command, docker, docker_env,
                                       **(json.loads(Path(shared).read_text()) if shared else {'sock': scratch/'sock'}))
        receipt.update(container=server.name, owner=server.owner, shared_server=bool(shared))
        command('netns', [unshare, '--user', '--map-root-user', '--net', 'true'])
        (scratch/'client-root').mkdir(mode=0o700)
        command('php-driver', php_command(unshare, php, scratch)+
                ['-r', 'if(!in_array("mysql",PDO::getAvailableDrivers(),true)){exit(1);}'],
                env=sealed_environment(scratch, PHPRC='', PHP_INI_SCAN_DIR=''))
        # The client mounts the release's dependencies read-only, so each file copies only Paymenter's own sources.
        app = scratch/'app'; original = native.prepare(source, app, share_vendor=True)
        (app/'vendor').unlink(); (app/'vendor').mkdir()
        installed = None
        if exercise is None:
            import build
            package = scratch/'package'
            archive = build.build(ROOT/'Domains', package)
            # build() verifies the archive members and the embedded manifest before extraction.
            installed = app/'extensions/Servers'
            with zipfile.ZipFile(package/archive['archive']) as zipped:
                zipped.extractall(installed)
        if not shared:
            receipt['image_id'] = image_id = json.loads(image.stdout)[0]['Id']
            server.start(image_id, isolation)
        for index, prefix in enumerate(prefixes):
            work = scratch/('work-'+str(index))
            work.mkdir(mode=0o700)
            worker_logs(work).mkdir(mode=0o700)
            php_args = php_command(unshare, php, scratch, app, work, vendor=Path(source)/'vendor')
            databases.append(database := 'schema_proof_'+str(index))
            server.sql('database', 'CREATE DATABASE '+database+' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;')
            env = php_environment(scratch, app, server.socket, database, server.password, prefix)
            if installed is not None:
                env['DOMAINS_SCHEMA_PACKAGE'] = str(installed/'Domains')
                result = command('lifecycle-'+str(index), php_args+[str(ROOT/'tests/Support/mariadb-schema.php')], env=env, timeout=180)
                proof = json.loads(result.stdout)
            else:
                proof = exercise(command, php_args, env, work)
            if not proof['complete'] or proof['prefix'] != prefix:
                raise AssertionError('Lifecycle did not complete for the intended prefix.')
            receipt['runs'].append(proof)
        receipt['complete'] = True
        return receipt
    finally:
        try:
            for sig in previous:
                signal.signal(sig, signal.SIG_IGN)
            try:
                if not shared:
                    if server and (removed := server.stop()) is not None:
                        receipt['container_removed'] = removed
                        if not removed:
                            receipt['complete'] = False
                elif databases:
                    # Whatever this leaves on the shared server, the runner finds after the file and fails it.
                    server.sql('drop', ''.join('DROP DATABASE IF EXISTS '+name+';' for name in databases), check=False)
                if original is not None:
                    receipt['dependency_unchanged'] = native.verify(source)[1] == original
                    if not receipt['dependency_unchanged']:
                        receipt['complete'] = False
            except Exception as error:
                receipt.update(complete=False, cleanup_error=type(error).__name__)
            finally:
                shutil.rmtree(scratch/'app', ignore_errors=True)
                receipt['seconds'] = time.monotonic()-began
                (scratch/'receipt.json').write_text(json.dumps(receipt, indent=2)+'\n')
                print(json.dumps({'complete': receipt['complete'], 'receipt': str(scratch/'receipt.json'), 'seconds': receipt['seconds'],
                                  'skipped': receipt.get('skipped')}), flush=True)
        finally:
            for sig, handler in previous.items():
                signal.signal(sig, handler)


if __name__ == '__main__':
    try:
        result = run()
        raise SystemExit(77 if result.get('skipped') else (0 if result['complete'] else 1))
    except Exception as error:
        print(type(error).__name__+': '+str(error), file=sys.stderr)
        raise SystemExit(1)
