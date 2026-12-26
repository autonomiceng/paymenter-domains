"""Private, reusable worker environments for the offline runner."""
# MIT, Copyright (c) 2026 Autonomic Engineering.
from concurrent.futures import ThreadPoolExecutor
from contextlib import contextmanager
from functools import partial
import hashlib
import json
import os
from pathlib import Path
import shutil
import stat
import subprocess
import sys
import tempfile
import uuid
import case_budget
import confine
import native
import installed_fixture
import php_suite

# Named test options and the one registered test each applies to.
TEST_OPTIONS = {'DOMAINS_TEST_MONEY_SCALE_FULL_MATRIX': 'tests/money-lock-scale-test.php'}
# Caller test settings every command receives unchanged; the image launcher forwards exactly these.
TEST_SETTINGS = ['DOMAINS_TEST_JOBS', 'DOMAINS_TEST_FIXTURE_COSTS', *TEST_OPTIONS]
# Runner controls and test settings that reach commands; other DOMAINS_TEST_ values stay with the caller.
RUNNER_ENV = ['DOMAINS_TEST_CGROUP', 'DOMAINS_TEST_BUDGET', 'DOMAINS_TEST_LIMITS', *TEST_SETTINGS]
# Caller inputs the runner reads itself, and the names it sets for its own commands, which a nested run inherits.
RUNNER_INPUTS = {'PAYMENTER_TEST_APP', 'DOMAINS_TEST_AE', 'DOMAINS_HOSTED_RUNC', 'DOMAINS_TEST_OVERLAY',
                 'DOMAINS_TEST_VENDOR_OPCODES', 'DOMAINS_TEST_VENDOR_DIGESTS'}
# Databases the runner prepares once, each by the script that exports it. Later scripts start from earlier databases.
SNAPSHOTS = {'tests/native-database.php': ['PAYMENTER_TEST'], 'tests/commerce-database.php': ['PAYMENTER_TEST_COMMERCE'],
             'tests/Support/export-catalogue.php': ['PAYMENTER_TEST_CATALOGUE'],
             'tests/Support/export-funded-registration.php': ['PAYMENTER_TEST_OPERATION', 'PAYMENTER_TEST_FUNDED']}
# A run of named tests prepares them too once it names this many native files. Preparing costs about 2 s once, and each
# file that restores a database instead of migrating and installing saves about 0.4 s. Fewer files install their own.
SNAPSHOT_FILES = 6
RUNNER_OUTPUTS = {'DOMAINS_TEST_RECEIPTS', 'DOMAINS_TEST_OPCODES', *('PAYMENTER_TEST_'+name for name in (
    'PHP CURL_EXTENSION FIXTURE NATIVE_EXTENSIONS').split()),
    *(name+suffix for names in SNAPSHOTS.values() for name in names for suffix in ('_DATABASE', '_DATABASE_SHA256'))}
# The only caller inputs a MariaDB command gets: the suite's scratch root, which keeps its socket path short, and the
# pinned PHP and app; mariadb_environment adds the daemon it admitted as DOCKER_HOST. Its home and runtime
# paths are private, and it seals its own Docker and PHP environments; it still runs unconfined.
MARIADB_INPUTS = ('TMPDIR', 'CONVERSION_MARIADB_PHP', 'PAYMENTER_TEST_APP')
MARIADB_HOST_PATHS = frozenset({'TMPDIR'})
# Writable per-user locations and nested resource receipts, each inside the command's own root.
PRIVATE_PATHS = {'HOME': 'home', 'XDG_CONFIG_HOME': 'home/.config', 'XDG_DATA_HOME': 'home/.local/share',
                 'XDG_STATE_HOME': 'home/.local/state', 'XDG_CACHE_HOME': 'cache', 'XDG_RUNTIME_DIR': 'run',
                 'TMPDIR': 'tmp', 'TMP': 'tmp', 'TEMP': 'tmp', 'DOMAINS_TEST_RECEIPTS': 'receipts'}
CONFINE = Path(__file__).resolve().parent/'confine.py'


def test_options(only=None):
    """The named test options this run requested. Given the run's ONLY selection, refuse an option whose test is not
    the whole selection, so a full matrix is never mistaken for, or mixed into, another run."""
    options = {name: os.environ[name] for name in TEST_OPTIONS if name in os.environ}
    if only is not None and (refused := [name for name in options if only != [TEST_OPTIONS[name]]]):
        raise ValueError(', '.join(refused)+' applies only to --only '+', '.join(TEST_OPTIONS[name] for name in refused))
    return options


def caller_settings(selected, only):
    """Refuse, before anything starts, caller test settings this run would not honor: a named option outside its ONLY
    test, or a DOMAINS_ or PAYMENTER_ value no command of the SELECTED suites would see, so tests never pass without a
    setting the caller believes applied. Values an outer runner recorded unchanged in RUNNER_SET_ENV, a JSON object of
    the test settings it gave its children, are not the caller's."""
    test_options(only)
    try:
        marked = json.loads(os.environ.get('RUNNER_SET_ENV') or '{}')
    except ValueError:
        marked = {}
    marked = marked if isinstance(marked, dict) else {}
    seen = {*RUNNER_ENV, *RUNNER_INPUTS, *RUNNER_OUTPUTS, *(['DOMAINS_MARIADB_READ_COMMITTED'] if 'mariadb' in selected else [])}
    fixes = {'DOMAINS_MARIADB_READ_COMMITTED': 'only --suite mariadb reads it; run that suite, or unset it'}
    if dropped := sorted(name for name, value in os.environ.items() if name.startswith(('DOMAINS_', 'PAYMENTER_'))
                         and name not in seen and marked.get(name) != value):
        raise ValueError('\n'.join(['Refused before starting; no test would see these caller variables:', *(
            f'  {name}: '+fixes.get(name, 'unset it, or add it to RUNNER_ENV in scripts/test_workers.py when tests must read it')
            for name in dropped)]))


def pinned_inputs(root, suites, selected, requested):
    """Require Paymenter for all app tests. Only named pairing tests require AE Stripe."""
    if not os.environ.get('PAYMENTER_TEST_APP'):
        raise ValueError('These tests require PAYMENTER_TEST_APP, the pinned Paymenter release: '+php_suite.RELEASE_FIX+'.')
    if native.ae_source(root) is not None:
        return set(), {'verified': True, 'skipped_checks': []}
    paths = requested or {path for kind in selected for path in suites.get(kind, ())}
    missing = {path for path in paths if path.startswith('tests/paired/')}
    if missing.intersection(requested):
        raise ValueError('The requested pairing tests require AE Stripe: '+native.AE_FIX+'.')
    if not os.environ.get('PHP_SUITE_OUTPUT'):
        print('AE Stripe absent. Omitting pairing checks. Run python3 scripts/bootstrap.py --download --only native to include them.', flush=True)
    # Mixed files still run. Record the unavailable checks separately from whole-file omissions.
    skipped = sorted(missing)
    if 'native' in selected or 'tests/test_receipt_lock_order_mariadb.py' in paths:
        skipped.append('receipt_owner_contract')
    if 'tests/test_class_references.py' in paths:
        skipped.append('class_references')
    if 'tests/acquisition-retirement-refusals-test.php' in paths:
        skipped.extend(['card_deposit_return', 'failed_card_fallback'])
    if 'tests/native-paid-refunds-test.php' in paths:
        skipped.extend(['card_capture', 'audit_rollback_before_send', 'refund_posting_and_replay', 'cancel_after_hosting_refund'])
    return missing, {'verified': False, 'skipped_checks': skipped}


def docker_daemon(environ):
    """The one Docker daemon a MariaDB run may use, resolved once from the caller's own ENVIRON before any command
    environment is sealed: DOCKER_HOST, else the endpoint of the caller's current Docker context. It must be a local
    unix:// socket that exists. Returns the receipt row; host is None, with the reason, when there is no daemon to
    admit, and the harness then skips. There is no default socket to fall back to."""
    host, source = environ.get('DOCKER_HOST'), 'DOCKER_HOST'
    if not host:
        docker = shutil.which('docker', path=environ.get('PATH', '/usr/bin:/bin'))
        if not docker:
            return {'host': None, 'source': None, 'refused': 'Docker unavailable.'}
        try:
            result = subprocess.run([docker, 'context', 'inspect'], env=dict(environ), capture_output=True, timeout=20)
            if result.returncode:
                raise ValueError(result.returncode)
            context, = json.loads(result.stdout)
            host, source = context['Endpoints']['docker']['Host'], 'context '+context['Name']
        except (OSError, subprocess.TimeoutExpired, ValueError, TypeError, KeyError):
            return {'host': None, 'source': 'context', 'refused': 'Current Docker context unreadable.'}
    if not isinstance(host, str) or not host.startswith('unix://'):
        raise ValueError('Only a local Unix-socket Docker daemon is supported ('+source+').')
    if not os.path.isabs(host.removeprefix('unix://')):
        raise ValueError('The Docker socket path must be absolute ('+source+'): '+host)
    try:
        socket = stat.S_ISSOCK(os.stat(host.removeprefix('unix://')).st_mode)
    except OSError:
        socket = False
    if not socket:
        return {'host': None, 'source': source, 'refused': 'Docker socket missing: '+host}
    return {'host': host, 'source': source, 'refused': None}


def mariadb_environment(environ, resources):
    """The caller inputs a MariaDB command gets, with the admitted daemon as DOCKER_HOST, and that daemon's receipt row."""
    daemon = docker_daemon(environ)
    inputs = {name: environ[name] for name in MARIADB_INPUTS if name in environ}
    if daemon['host']:
        inputs['DOCKER_HOST'] = daemon['host']
        if not inputs.get('CONVERSION_MARIADB_PHP'):
            directory = resources.enter_context(tempfile.TemporaryDirectory(prefix='mariadb-client-'))
            root, image = resources.enter_context(php_suite.image_root(Path(directory)))
            inputs.update(CONVERSION_MARIADB_PHP=str(root/'usr/bin/php8.4'), DOMAINS_MARIADB_CLIENT_ROOT=str(root))
            daemon['client_image'] = image
    return inputs, daemon


def runtime_hashes(root):
    # Verified Debian archives contain relative library/documentation links.
    return {str(path.relative_to(root)): ('link', os.readlink(path)) if path.is_symlink()
            else ('file', hashlib.sha256(path.read_bytes()).hexdigest())
            for path in sorted(root.rglob('*')) if path.is_symlink() or path.is_file()}


def environment(index, *, env, output, runtime, runtime_snapshot):
    directory = output/'workers'/str(index)
    directory.mkdir(parents=True)
    child = dict(env, PYTHONDONTWRITEBYTECODE='1')
    if runtime:
        # The wide runner seals its verified runtime inside a private mount namespace.
        # Sharing those read-only inodes also shares executable/library pages between workers.
        # Ordinary runs retain private copies, including their mutation guards.
        shared_runtime = bool(os.statvfs(runtime).f_flag & os.ST_RDONLY)
        copy = runtime if shared_runtime else directory/'runtime'
        if not shared_runtime:
            shutil.copytree(runtime, copy, symlinks=True)
            if runtime_hashes(copy) != runtime_snapshot:
                raise RuntimeError('Worker PHP runtime copy changed.')
        for name in ['PAYMENTER_TEST_PHP', 'PAYMENTER_TEST_CURL_EXTENSION',
                     'PAYMENTER_TEST_NATIVE_EXTENSIONS', 'LD_LIBRARY_PATH']:
            if name in child:
                child[name] = str(copy/Path(child[name]).relative_to(runtime))
    return child


def prepared_hashes(fixture, vendor_hashes=None):
    if vendor_hashes is None:
        vendor = (fixture/'vendor').resolve(strict=True)
        vendor_hashes = {'vendor/'+name: digest for name, digest in native.admitted_vendor_hashes(vendor).items()}
    snapshot = dict(vendor_hashes)
    for entry in fixture.iterdir():
        if entry.name == 'vendor':
            continue
        if entry.is_symlink():
            raise ValueError('Fixture dependency path is linked.')
        if entry.is_dir():
            snapshot.update({entry.name+'/'+name: digest for name, digest in native.hashes(entry).items()})
        elif entry.is_file():
            snapshot[entry.name] = hashlib.sha256(entry.read_bytes()).hexdigest()
    return snapshot


def environments(env, output, jobs, runtime=None):
    """Each worker's environment. Workers share the fixture, which every command sees through its own writable view."""
    output = output.resolve()
    runtime_snapshot = runtime_hashes(runtime) if runtime else None
    create = partial(environment, env=env, output=output, runtime=runtime, runtime_snapshot=runtime_snapshot)
    # Commands start only after every private copy has been verified.
    with ThreadPoolExecutor(max_workers=jobs) as pool:
        workers = list(pool.map(create, range(jobs)))
    return workers, runtime_snapshot


def record_source_check(rows, match, *, worker=None):
    unchanged, error = match
    if not unchanged:
        scope = 'suite' if worker is None else 'worker'
        print(json.dumps({'source_mismatch': scope, 'worker': worker,
                          'commands': [row['argv'] for row in rows]}), flush=True)
    for row in rows:
        if worker is not None or not unchanged:
            row.update(runtime_unchanged=unchanged, guard_complete=True,
                       runtime_error=None if unchanged else f"Source changed for worker {row['worker']}: {error or 'digest mismatch'}")


def verify_worker(env, *, runtime_snapshot):
    if runtime_snapshot is not None:
        runtime = Path(env['PAYMENTER_TEST_PHP']).parents[2]
        if runtime_hashes(runtime) != runtime_snapshot:
            raise RuntimeError('Worker PHP runtime changed.')


def verify(workers, runtime_snapshot):
    check = partial(verify_worker, runtime_snapshot=runtime_snapshot)
    with ThreadPoolExecutor(max_workers=max(1, len(workers))) as pool:
        list(pool.map(check, workers))


def pristine_fixture_check(env, original):
    """The final check of the fixture against its state now. With ORIGINAL, the admitted dependency snapshot, the
    runner verifies that dependency in the same final guard, walking its whole vendor tree. A fixture whose vendor is
    that shared tree then reuses the walk while the tree's watch saw no change, instead of walking it again."""
    fixture = Path(env['PAYMENTER_TEST_FIXTURE'])
    vendor = fixture/'vendor'
    vendor_hashes = None if original is None else {name: digest for name, digest in original.items()
                                                  if name.startswith('vendor/')}
    snapshot = prepared_hashes(fixture, vendor_hashes)
    shared = vendor.resolve(strict=True) if vendor.is_symlink() else None
    return partial(native.verify, fixture, fixture_snapshot=snapshot, shared_vendor=shared,
                   force_vendor=shared is None or original is None)


def case_environment(env: dict[str, str], root: Path, *, keep: frozenset[str] = frozenset()) -> dict[str, str]:
    """Point home, cache, runtime and temporary paths into ROOT; KEEP names caller values that stay."""
    child = dict(env, **php_suite.FIXED_INPUTS)
    for name, relative in PRIVATE_PATHS.items():
        if name in keep and name in env:
            continue
        path = root/relative
        path.mkdir(mode=0o700, parents=True, exist_ok=True)
        child[name] = str(path)
    return child


@contextmanager
def case_root(env: dict[str, str], cases: Path, *, keep: frozenset[str] = frozenset()):
    """A private, exclusively created root in CASES for one command, with its home, cache and scratch paths."""
    cases.mkdir(mode=0o700, exist_ok=True)
    root = cases/('domains-case-'+uuid.uuid4().hex)
    root.mkdir(mode=0o700)
    try:
        yield root, case_environment(env, root, keep=keep)
    finally:
        # The kernel leaves the app view's work directory without access.
        work = root/confine.APP_WORK/'work'
        if work.is_dir():
            work.chmod(0o700)
        shutil.rmtree(root)


@contextmanager
def command_environment(env: dict[str, str], cases: Path, *, keep: frozenset[str] = frozenset()):
    """case_root() for a command. With a fixture set, confined() gives the command its own writable view of that app,
    which may hold one installed lifecycle directly; see installed_fixture.lifecycle()."""
    with case_root(env, cases, keep=keep) as (root, child):
        if env.get('PAYMENTER_TEST_FIXTURE'):
            child['PAYMENTER_TEST_FIXTURE'] = str(root/confine.COMMAND_APP)
            (root/installed_fixture.DISPOSABLE).write_text(confine.COMMAND_APP)
            if opcodes := env.get('DOMAINS_TEST_OPCODES'):
                child['DOMAINS_TEST_OPCODES'] = str(link_opcodes(Path(opcodes), root/'opcodes'))
        yield root, child


def link_opcodes(shared: Path, directory: Path) -> Path:
    """PHP requires a writable cache directory. Give the command its own, whose one entry, PHP's build directory, is the
    shared one: the command reads the prepared opcodes and cannot change them."""
    directory.mkdir(mode=0o700)
    for build in shared.iterdir():
        (directory/build.name).symlink_to(build, target_is_directory=True)
    return directory


# Runner self-tests that run the real runner, which confines its own commands; every other command loses CAP_SETFCAP.
NESTED = frozenset({'tests/test_runner.py'})


def confined(argv: list[str], root: Path, *, nested: bool = False, hide_siblings: bool = False,
             app: str | None = None, writable: list[Path] | None = None) -> list[str]:
    """ARGV run so that its case ROOT and the WRITABLE directories are the only places it can write; only a NESTED
    command may confine another. With APP, the command sees that shared app in its case root and changes only its view."""
    return [sys.executable, '-I', '-S', str(CONFINE), *(['--nested'] if nested else []),
            *(['--hide-siblings'] if hide_siblings else []), *(['--app', str(app)] if app else []),
            *(argument for path in writable or [] for argument in ('--writable', str(path))), str(root), '--', *argv]


@contextmanager
def delegated_subtree(env: dict[str, str], phased: bool):
    """For a PHASED command, which limits its own phases, a private subtree of ENV's suite cgroup and ENV pointing at
    it, so its phases cannot reach a sibling's limits; otherwise ENV unchanged. Each phase drains and removes its own
    group, and the subtree is removed after the command."""
    if not phased:
        yield env, None
        return
    subtree = Path(env['DOMAINS_TEST_CGROUP'])/('phases-'+uuid.uuid4().hex)
    subtree.mkdir()
    try:
        (subtree/'cgroup.subtree_control').write_text('+memory')
        yield dict(env, DOMAINS_TEST_CGROUP=str(subtree)), subtree
    finally:
        for child in sorted(subtree.glob('test-*')):
            case_budget.drain(child)
            child.rmdir()
        subtree.rmdir()


def prepare(env, output, root, script, writable, settings, options=(), *, adopt=True):
    """Run a preparation SCRIPT as commands run, where it can also write WRITABLE. With ADOPT, what it generated in its
    app, compiled views and package manifests, becomes part of the fixture."""
    writable.mkdir(exist_ok=True)
    with command_environment(env, output/'cases') as (case, child):
        subprocess.run(confined([str(root/'scripts/php-test'), *options, script], case, hide_siblings=True,
                                app=env['PAYMENTER_TEST_FIXTURE'], writable=[writable]),
                       cwd=root, env=dict(child, **settings), check=True, timeout=60)
        for area in ('bootstrap/cache', 'storage/framework/views') if adopt else ():
            if (generated := case/confine.APP_CHANGES/area).is_dir():
                shutil.copytree(generated, Path(env['PAYMENTER_TEST_FIXTURE'])/area, dirs_exist_ok=True)


def prepare_fixture(source, fixture, output, *, shared, reuse):
    """native.prepare, admitting the vendor tree from DOMAINS_TEST_VENDOR_DIGESTS, the digests the host kept from earlier
    runs (see php_suite.kept_vendor), when REUSE: only a run of named tests, never a complete one. Leaves what it
    admitted in OUTPUT for the host to keep."""
    if kept := os.environ.get('DOMAINS_TEST_VENDOR_DIGESTS'):
        with native.keep_admission(Path(source)/'vendor', kept, output/php_suite.VENDOR_DIGESTS, reuse=reuse):
            return native.prepare(source, fixture, share_vendor=shared)
    return native.prepare(source, fixture, share_vendor=shared)


def prepare_databases(env, output, root):
    """Export each shared starting database. Commands restore them into private in-memory databases."""
    directory = output/'databases'
    for script, names in SNAPSHOTS.items():
        paths = {name: directory/(name.lower()+'.sql') for name in names}
        prepare(env, output, root, script, directory, {name+'_EXPORT': str(path) for name, path in paths.items()})
        for name, path in paths.items():
            env.update({name+'_DATABASE': str(path), name+'_DATABASE_SHA256': hashlib.sha256(path.read_bytes()).hexdigest()})


def prepare_opcodes(env, output, root, *, whole):
    """Compile once the PHP and Blade sources native tests load, at the paths every command sees. A WHOLE run compiles
    everything from its own tree: a kept build is found by the dependency's path and pins, not its bytes, and a complete
    run is signing evidence. A run of named tests takes the Paymenter dependency's opcodes from
    DOMAINS_TEST_VENDOR_OPCODES, kept between runs (see php_suite.kept_vendor) and compiled into it only when it has
    none yet, and leaves the rest for each command to compile."""
    opcodes = output/'opcodes'
    vendor = Path(env['PAYMENTER_TEST_FIXTURE'])/'vendor'
    # Opcodes name their source's path, so only a fixture reading the shared vendor tree can use kept ones.
    if shared := not whole and bool(kept := os.environ.get('DOMAINS_TEST_VENDOR_OPCODES')) and vendor.is_symlink():
        vendor = vendor.resolve(strict=True)
        build = vendor_opcodes(env, output, root, Path(kept), vendor)
        link = opcodes/build.name/vendor.relative_to('/')
        link.parent.mkdir(parents=True)
        link.symlink_to(build, target_is_directory=True)
    if whole:
        compile_opcodes(env, output, root, opcodes, '')
    if shared or whole:
        env['DOMAINS_TEST_OPCODES'] = str(opcodes)


def vendor_opcodes(env, output, root, kept, vendor):
    """KEPT's opcode build directory, holding the opcodes of the VENDOR tree; compiled first when KEPT has no BUILT
    mark, which only a finished build writes."""
    if not (kept/php_suite.VENDOR_BUILT).is_file():
        compiled = kept/'compiled'
        compile_opcodes(env, output, root, compiled, 'vendor')
        build, = compiled.iterdir()
        # Keep only the vendor tree; what booting compiled elsewhere lives at this run's own paths.
        (build/vendor.relative_to('/')).rename(kept/build.name)
        shutil.rmtree(compiled)
        (kept/php_suite.VENDOR_BUILT).touch()
    build, = (path for path in kept.iterdir() if path.is_dir())
    return build


def compile_opcodes(env, output, root, directory, part):
    # Write every file straight to the cache, however new it is and however many there are. A run that builds the
    # vendor part keeps none of its app's files, so its tests start from the fixture a run reusing that part sees.
    prepare(env, output, root, 'tests/Support/prepare-opcodes.php', directory,
            {'DOMAINS_TEST_OPCODES': str(directory), 'DOMAINS_TEST_OPCODES_PART': part},
            ['-d', 'opcache.file_cache_only=1', '-d', 'opcache.file_update_protection=0'], adopt=part != 'vendor')


def installed_phases(path):
    name = Path(path).name
    return name.endswith('.py') and (name.startswith('test_installed_package') or name == 'test_installed_namesilo_enrollment.py')


def phase_results(stdout):
    rows = []
    for line in stdout.decode(errors='replace').splitlines():
        try:
            row = json.loads(line)
        except ValueError:
            continue
        if isinstance(row, dict) and row.get('timing') == 'installed_case':
            rows.append(row)
    return rows


def seal_path(path, *, release=False):
    """Share verified inputs read-only inside the wide runner's private mount namespace."""
    if os.environ.get('DOMAINS_TEST_OVERLAY') != '1':
        return
    path = str(path)
    if release:
        subprocess.run(['umount', path], check=True)
    else:
        subprocess.run(['mount', '--bind', path, path], check=True)
        try:
            subprocess.run(['mount', '-o', 'remount,bind,ro', path], check=True)
        except BaseException:
            subprocess.run(['umount', path], check=True)
            raise


def seal_vendor(fixture, *, release=False):
    seal_path(fixture/'vendor', release=release)
