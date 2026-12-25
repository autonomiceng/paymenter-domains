"""Build the PHP 8.4 image and run a suite inside the caller's Linux cgroup."""
import contextlib
from contextlib import contextmanager
import errno
import fcntl
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import time
import uuid

SCRIPTS = Path(__file__).resolve().parent
RECIPE = SCRIPTS / 'php-suite.Dockerfile'
RUNTIME = Path('/opt/php-suite/runtime')
CGROUP = Path('/sys/fs/cgroup')
SCOPE_OUTPUT_PREFIX = 'domains-tests-scope-'
# Written last into a vendor opcode build, so a run keeps only a finished one; and the vendor digests a run admitted,
# in its output. See kept_vendor.
VENDOR_BUILT, VENDOR_DIGESTS = 'built', 'vendor-digests.json'
# How to restore the pinned Paymenter release that native and UI runs read from PAYMENTER_TEST_APP.
RELEASE_FIX = ('prepare it with the download and Composer install steps in .github/workflows/native.yml, then set '
               'PAYMENTER_TEST_APP to its canonical path')
# Every suite process sees the same locale, zone and Git configuration, whatever the caller's.
FIXED_INPUTS = {'LANG': 'C.UTF-8', 'LC_ALL': 'C.UTF-8', 'TZ': 'UTC', 'GIT_CONFIG_NOSYSTEM': '1',
                'GIT_CONFIG_GLOBAL': os.devnull, 'GIT_OPTIONAL_LOCKS': '0', 'PYTHONDONTWRITEBYTECODE': '1'}


def host_environment():
    """The caller's environment for Git, Docker and tar on the host, with the fixed inputs and no Git or tar
    overrides, so checkout inspection and image export see the same inputs whatever the caller set."""
    kept = {key: value for key, value in os.environ.items() if not key.startswith('GIT_') and key != 'TAR_OPTIONS'}
    return dict(kept, **FIXED_INPUTS, GIT_NO_REPLACE_OBJECTS='1')


def runtime(*, native):
    root = RUNTIME
    if not os.statvfs(root).f_flag & os.ST_RDONLY:
        raise RuntimeError('Suite PHP runtime must be mounted read-only.')
    return root, root/'usr/bin/php8.4', root/'usr/lib/php/20240924/curl.so'


def installed_versions():
    version = subprocess.check_output([RUNTIME/'usr/bin/php8.4', '-n', '-r', 'echo PHP_VERSION;'], text=True)
    rows = subprocess.check_output(['dpkg-query', '-W', '-f=${db:Status-Status} ${Package} ${Version}\n',
                                    'php*'], text=True)
    packages = {name: release for status, name, release in (row.split(' ', 2) for row in rows.splitlines())
                if status == 'installed'}
    return version, packages


def image_tag():
    digest = hashlib.sha256(RECIPE.read_bytes()).hexdigest()
    return 'domains-php-suite:' + digest


def image_id():
    try:
        return subprocess.check_output(['docker', 'image', 'inspect', '--format', '{{.Id}}', image_tag()], text=True,
                                       env=host_environment()).strip()
    except subprocess.CalledProcessError:
        raise RuntimeError('PHP suite image '+image_tag()+' could not be inspected (Docker error above): start Docker if '
                           'it is down, otherwise run python3 scripts/bootstrap.py --download to build it.') from None


def build():
    # Refresh apt on explicit builds while reusing the large browser layer.
    with RECIPE.open('rb') as recipe:
        subprocess.run(['docker', 'build', '--platform', 'linux/amd64', '--no-cache-filter', 'php-runtime',
                        '-t', image_tag(), '-'], stdin=recipe, check=True, env=host_environment())


@contextmanager
def image_container(image):
    cid = subprocess.check_output(['docker', 'create', '--pull=never', image, 'true'], text=True, env=host_environment()).strip()
    try:
        yield cid
    finally:
        subprocess.run(['docker', 'rm', '-v', cid], check=True, stdout=subprocess.DEVNULL, env=host_environment())


def extract_image(image, root):
    root.mkdir()
    root.chmod(0o755)
    with image_container(image) as cid:
        with subprocess.Popen(['docker', 'export', cid], stdout=subprocess.PIPE, env=host_environment()) as export:
            try:
                subprocess.run(['tar', '--no-same-owner', '--same-permissions', '--exclude=dev/*', '-xf', '-', '-C', str(root)],
                               stdin=export.stdout, check=True, env=host_environment())
            finally:
                export.stdout.close()
            if export.wait():
                raise RuntimeError('PHP suite image export failed.')


def cache_root():
    cache = Path(os.environ.get('XDG_CACHE_HOME') or Path.home()/'.cache').resolve()/'domains-php-suite'
    cache.mkdir(mode=0o700, parents=True, exist_ok=True)
    return cache


@contextmanager
def image_root(bundle):
    image = image_id()
    root = bundle/'rootfs'
    cache = cache_root()
    # Invalidate images extracted with the caller's umask.
    extracted = cache/('image-'+hashlib.sha256(('preserve-modes:'+image).encode()).hexdigest())
    # Protect publication and copying from a concurrent run replacing the cached image.
    with (cache/'lock').open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        for abandoned in cache.glob('extract-*'):
            shutil.rmtree(abandoned)
        if not extracted.is_dir():
            with tempfile.TemporaryDirectory(prefix='extract-', dir=cache) as directory:
                pending = Path(directory)/'rootfs'
                extract_image(image, pending)
                pending.rename(extracted)
            for old in cache.glob('image-*'):
                if old != extracted:
                    shutil.rmtree(old)
        # runc creates mount targets in the bundle before mounting the root read-only.
        # Copy the directory tree and share file inodes when both paths are on the same filesystem.
        copy = '--link' if extracted.stat().st_dev == bundle.stat().st_dev else '--reflink=auto'
        subprocess.run(['cp', '-a', copy, '--', str(extracted), str(root)], check=True, env=host_environment())
    yield root, image


@contextmanager
def kept_vendor(image, root, vendor, output, env, mounts):
    """Give the run, read-only, what earlier runs kept of the pinned Paymenter VENDOR tree: its opcodes, keyed by all
    that compiles them (the image, the release at its path, and the PHP settings and file list of the runner's compile)
    and read only by runs of named tests, and its file digests, keyed by its path. What the run builds or updates in OUTPUT is kept after it when the run
    found the dependency unchanged."""
    import native  # Imported here because it loads this module.
    def key(*parts):
        return hashlib.sha256('\0'.join(parts).encode()).hexdigest()
    settings = [hashlib.sha256((root/name).read_bytes()).hexdigest()
                for name in ('scripts/php-test', 'tests/Support/prepare-opcodes.php')]
    cache = cache_root()
    opcodes = cache/('opcodes-'+key(image, native.COMMIT, native.LOCK_SHA256, str(vendor), *settings))
    digests = cache/('digests-'+key(str(vendor)))
    # What this run may write for later ones: an opcode build when none is kept, and the digests it admitted.
    made = {output/'vendor-opcodes': opcodes, output/VENDOR_DIGESTS: digests}
    for kept in (opcodes, digests):
        if kept.exists():
            os.utime(kept)
            mounts[kept] = kept
    built = opcodes.is_dir()
    if not built:
        (output/'vendor-opcodes').mkdir()
    env.update(DOMAINS_TEST_VENDOR_OPCODES=str(opcodes if built else output/'vendor-opcodes'),
               DOMAINS_TEST_VENDOR_DIGESTS=str(digests))
    try:
        yield
        try:
            unchanged = json.loads((output/'receipt.json').read_text()).get('dependency_unchanged') is True
        except (OSError, ValueError):
            unchanged = False
        if finished := {path: kept for path, kept in made.items()
                        if unchanged and (path.is_file() or (path/VENDOR_BUILT).is_file())}:
            keep(cache, finished)
    finally:
        for path in made:
            if path.is_dir():
                shutil.rmtree(path)
            elif path.exists():
                path.unlink()


def keep(cache, finished):
    """Publish each FINISHED file or directory at its kept path by rename: newer digests replace kept ones, and an
    opcode key keeps its first build. Then remove what no run used for a day."""
    with (cache/'lock').open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        for path, kept in finished.items():
            try:
                if path.is_file() or not kept.exists():
                    path.replace(kept)
            except OSError as error:
                if error.errno != errno.EXDEV:
                    raise
                print('Vendor opcodes and digests are not kept between runs: put TMPDIR on the filesystem of '
                      +str(cache)+'.', file=sys.stderr)
        for old in [*cache.glob('opcodes-*'), *cache.glob('digests-*')]:
            if old in finished.values() or old.stat().st_mtime > time.time()-86400:
                continue
            if old.is_dir():
                shutil.rmtree(old)
            else:
                old.unlink()


def git_inputs(root):
    """A linked checkout requires both its private index and its common object store."""
    paths = [Path(subprocess.check_output(['git', '-C', str(root), 'rev-parse', '--path-format=absolute', flag],
                                          text=True, env=host_environment()).strip()) for flag in ('--git-dir', '--git-common-dir')]
    pending = [paths[-1]/'objects']
    seen = set()
    while pending:
        directory = pending.pop()
        if directory in seen:
            continue
        seen.add(directory)
        links = directory/'info/alternates'
        if links.exists():
            for line in links.read_text().splitlines():
                target = (directory/line).resolve(strict=True)
                if not (target/'pack').is_dir():
                    raise ValueError('Invalid Git alternate object directory.')
                paths.append(target)
                pending.append(target)
    return paths


def membership():
    return Path(next(line[3:] for line in Path('/proc/self/cgroup').read_text().splitlines() if line.startswith('0::/')))


def configure(bundle, rootfs, argv, cwd, env, mounts, writable, temporary):
    name = 'php-' + uuid.uuid4().hex
    runc = os.environ.get('DOMAINS_HOSTED_RUNC') or 'runc'
    subprocess.run([runc, 'spec', '--rootless'], cwd=bundle, check=True)
    path = bundle/'config.json'
    config = json.loads(path.read_text())
    config['root'] = {'path': str(rootfs), 'readonly': True}
    config['process'].update(terminal=False, cwd=str(cwd), args=argv,
                             env=[key+'='+str(value) for key, value in env.items()])
    # scripts/confine.py maps this container's root into each command's user namespace, which the kernel allows
    # only to a creator holding CAP_SETFCAP. It acts only inside this rootless container's namespace, and confine.py
    # drops it before any command other than the runner's own tests starts.
    for kind in ('bounding', 'effective', 'permitted'):
        config['process']['capabilities'][kind].append('CAP_SETFCAP')
    # An implicit runc cgroup may be a sibling of the caller, outside its memory and swap limits.
    config['linux']['cgroupsPath'] = str(membership()/name)
    config['linux']['namespaces'] = [n for n in config['linux']['namespaces'] if n['type'] != 'cgroup']
    config['linux']['namespaces'].append({'type': 'network'})
    # Parent mounts must precede their children, including output binds under /tmp.
    extra = [{'destination': str(dest), 'source': str(src), 'type': 'bind',
              'options': ['rbind', 'nosuid', 'nodev', 'rw' if dest in writable else 'ro']}
             for dest, src in mounts.items()]
    extra.extend({'destination': str(dest), 'source': 'tmpfs', 'type': 'tmpfs',
                  'options': ['nosuid', 'nodev', 'mode=1777']} for dest in temporary)
    config['mounts'].extend(sorted(extra, key=lambda mount: len(Path(mount['destination']).parts)))
    # Mask local credential files when a developer runs from their ordinary checkout.
    blank = bundle/'empty'
    blank.mkdir()
    blank_file = bundle/'empty-file'
    blank_file.touch()
    for private in (cwd/'.local', cwd/'.env', cwd/'apps/paymenter/.local', cwd/'apps/paymenter/.env'):
        if private.exists():
            config['mounts'].append({'destination': str(private), 'source': str(blank if private.is_dir() else blank_file),
                                     'type': 'bind', 'options': ['bind', 'ro', 'nosuid', 'nodev', 'noexec']})
    path.write_text(json.dumps(config))
    return [runc, '--root', str(bundle/'state'), '--rootless=true'], name


def log_runc_attachment(pid):
    # The parent has crossed exec. The kernel journal records its child's namespace transition.
    proc = Path('/proc')/str(pid)
    attr = 'attr/apparmor/current'
    fields = [f'Hosted runc pid={pid} uid={os.geteuid()}']
    for name, read in (('exe', (proc/'exe').readlink),
                       ('profile', lambda: (proc/attr).read_text().strip()),
                       ('service_profile', lambda: (Path('/proc/self')/attr).read_text().strip())):
        try:
            value = read()
        except OSError as error:
            value = f'<unavailable: {error}>'
        fields.append(f'{name}={value}')
    print(' '.join(fields), file=sys.stderr, flush=True)


def run_bundle(bundle, rootfs, argv, cwd, env, mounts, *, writable=(), temporary=()):
    cli, name = configure(bundle, rootfs, argv, cwd, env, mounts, writable, temporary)
    try:
        command = [*cli, 'run', '--bundle', str(bundle), name]
        if not os.environ.get('DOMAINS_HOSTED_RUNC'):
            return subprocess.run(command).returncode
        with subprocess.Popen(command) as process:
            try:
                log_runc_attachment(process.pid)
                return process.wait()
            except BaseException:
                process.kill()
                raise
    finally:
        if (bundle/'state'/name).exists():
            subprocess.run([*cli, 'delete', '--force', name], check=True)


def grant_scope(*, reexec=None):
    """Use the current dedicated scope, or request one in the caller's slice."""
    current = CGROUP/membership().relative_to('/')
    dedicated = (current.name.endswith(('.scope', '.service')) and
                 set((current/'cgroup.procs').read_text().split()) == {str(os.getpid())})
    if dedicated and not all((current/file).is_file() for file in ('memory.max', 'memory.swap.max')):
        raise RuntimeError('The requested systemd scope needs a delegated memory controller with swap limits.')
    if dedicated and (current/'memory.max').read_text().strip() != 'max' and (current/'memory.swap.max').read_text().strip() == '0':
        controller = current/'php-controller'
        controller.mkdir()
        (controller/'cgroup.procs').write_text(str(os.getpid()))
        (current/'cgroup.subtree_control').write_text('+memory')
        return current
    # Never escape a caller's limited leaf to acquire a sibling scope.
    parent = next((p for p in (current, *current.parents) if p.name.endswith('.slice')), None)
    leaf = current
    while leaf != parent and leaf.is_relative_to(CGROUP) and leaf != CGROUP:
        if any((leaf/file).is_file() and (leaf/file).read_text().strip() != 'max'
               for file in ('memory.max', 'memory.swap.max')):
            raise RuntimeError('Run the suite directly in its delegated memory scope.')
        leaf = leaf.parent
    parent_slice = parent.name if parent else None
    command = ['systemd-run', '--user', '--scope', '-q', '-p', 'Delegate=yes',
               '-p', 'MemoryMax=2G', '-p', 'MemorySwapMax=0']
    if parent_slice:
        command += ['--slice='+parent_slice]
    (reexec or os.execvp)(command[0], [*command, '--', sys.executable, *sys.argv])


def write_incomplete_receipt(receipt, phase, coverage):
    receipt.write_text(json.dumps(dict(complete=False, phase=phase, coverage=coverage, runtime_unchanged=False))+'\n')


def domains(root, arguments, *, coverage, history=None):
    output = None
    phase = 'setup'

    def start_scope(file, argv):
        nonlocal output
        if output is not None:
            raise RuntimeError('The requested systemd scope did not admit the suite.')
        # systemd-run can fail after replacing this process, before Python reenters.
        output = Path(tempfile.mkdtemp(prefix=SCOPE_OUTPUT_PREFIX)).resolve()
        receipt = output/'receipt.json'
        write_incomplete_receipt(receipt, phase, coverage)
        print('Suite startup receipt: '+str(receipt), file=sys.stderr, flush=True)
        os.execvpe(file, argv, dict(os.environ, PHP_SUITE_SCOPE_OUTPUT=output.name))

    try:
        root = root.resolve()
        if name := os.environ.pop('PHP_SUITE_SCOPE_OUTPUT', None):
            if not name.startswith(SCOPE_OUTPUT_PREFIX) or Path(name).name != name:
                raise ValueError('Invalid suite startup output directory.')
            pending = Path(tempfile.gettempdir()).resolve()/name
            if pending.resolve(strict=True) != pending or not (pending/'receipt.json').is_file():
                raise ValueError('Invalid suite startup output directory.')
            output = pending
        existing = os.environ.get('DOMAINS_TEST_CGROUP')
        group = Path(existing) if existing else grant_scope(reexec=start_scope)
        group = group.resolve(strict=True)
        if (group == CGROUP or not group.is_relative_to(CGROUP)
                or not (CGROUP/membership().relative_to('/')).is_relative_to(group)
                or 'memory' not in (group/'cgroup.subtree_control').read_text().split()):
            raise RuntimeError('The test cgroup must contain the suite controller.')
        if output is None:
            output = Path(tempfile.mkdtemp(prefix='domains-tests-')).resolve()
        else:
            # The admitted runner owns this directory and writes its own receipt.
            (output/'receipt.json').unlink()
        budget = root/'scripts/case_budget.py'
        # The runner's own home; each command gets a private one inside its case root.
        home = output/'home'
        home.mkdir(mode=0o700)
        env = dict(FIXED_INPUTS, PATH='/usr/local/bin:/usr/bin:/bin', HOME=str(home), TMPDIR=str(output),
                   GIT_NO_REPLACE_OBJECTS='1', DOMAINS_TEST_CGROUP=str(group),
                   DOMAINS_TEST_BUDGET=str(budget))
        # A delegated wide run supplies its own per-category limits. The repository
        # controller enforces both profiles and writes the same per-command receipts.
        if existing and Path(os.environ['DOMAINS_TEST_BUDGET']) != budget:
            env['DOMAINS_TEST_LIMITS'] = 'wide'
        mounts = {path: path for path in [root, output, group]}
        if (root/'.git').exists():
            mounts.update({path: path for path in git_inputs(root)})
        if source := os.environ.get('PAYMENTER_TEST_APP'):
            app = Path(source)
            if not app.is_absolute() or not app.is_dir() or app.resolve() != app or (app/'.env').exists():
                raise ValueError('PAYMENTER_TEST_APP='+source+' is not a canonical pristine development dependency: '+RELEASE_FIX+'.')
            archive = app/'.paymenter-source.tar'
            if archive.is_symlink() or not archive.is_file():
                raise ValueError('Pinned Paymenter release archive is required at '+str(archive)+': '+RELEASE_FIX+'.')
            mounts[app] = app
            env['PAYMENTER_TEST_APP'] = source
        import test_workers  # Imported here because it imports this module.
        env.update({key: os.environ[key] for key in test_workers.TEST_SETTINGS if key in os.environ})
        if history:
            history = Path(history).resolve(strict=True)
            if not history.is_file():
                raise ValueError('Timing receipt must be a regular file.')
            mounts[history] = history
            arguments = [*arguments, '--timings-from', str(history)]
        env.update(NODE_PATH='/opt/php-suite/node_modules', PLAYWRIGHT_BROWSERS_PATH='/opt/php-suite/browsers')
        phase = 'container'
        with tempfile.TemporaryDirectory(prefix='php-bundle-') as name:
            bundle = Path(name)
            with image_root(bundle) as (rootfs, image), contextlib.ExitStack() as stack:
                env['PHP_SUITE_IMAGE'] = image
                env['PHP_SUITE_OUTPUT'] = str(output)
                if source:
                    # A missing vendor tree is refused inside, with the fix, when the runner verifies the dependency.
                    stack.enter_context(kept_vendor(image, root, (app/'vendor').resolve(), output, env, mounts))
                # The checkout and /tmp stay read-only; each command can write only inside its case root under the output.
                code = run_bundle(bundle, rootfs, ['python3', str(root/'scripts/test.py'), *arguments],
                                  root, env, mounts, writable=(output, group))
        receipt = output/'receipt.json'
        if not code and (not receipt.is_file() or json.loads(receipt.read_text()).get('complete') is not True):
            raise RuntimeError('Container exited successfully without a complete suite receipt: '+str(receipt))
        return code
    finally:
        if output is None:
            output = Path(tempfile.mkdtemp(prefix='domains-tests-')).resolve()
        receipt = output/'receipt.json'
        if not receipt.exists():
            write_incomplete_receipt(receipt, phase, coverage)
            print('Suite startup or execution failed; receipt: '+str(receipt), file=sys.stderr)


@contextmanager
def session(cwd, mounts, *, writable=(), temporary=(), pass_env=()):
    """Keep one image namespace for commands admitted in separate host cgroups."""
    with tempfile.TemporaryDirectory(prefix='php-session-') as directory:
        bundle = Path(directory)
        with image_root(bundle) as (rootfs, image):
            cli, name = configure(bundle, rootfs, ['/bin/sleep', 'infinity'], cwd, {}, mounts, writable, temporary)
            try:
                subprocess.run([*cli, 'run', '--detach', '--pid-file', str(bundle/'pid'),
                                '--bundle', directory, name], check=True)
                pid = int((bundle/'pid').read_text())
                proc = Path('/proc')/str(pid)
                descriptor = bundle/'session.json'
                descriptor.write_text(json.dumps({'pid': pid, 'namespace': (proc/'ns/mnt').stat().st_ino,
                                                  'image': image, 'pass_env': list(pass_env)}))
                yield descriptor, image
            finally:
                if (bundle/'state'/name).exists():
                    subprocess.run([*cli, 'delete', '--force', name], check=True)


def enter(descriptor, argv):
    """Join the verified namespaces; the process and its children keep the caller's cgroup."""
    record = json.loads(Path(descriptor).read_text())
    proc = os.open('/proc/'+str(int(record['pid'])), os.O_DIRECTORY | os.O_RDONLY)
    try:
        # Pin the proc directory before checking its mount namespace. A recycled
        # PID cannot redirect nsenter. No file descriptors are passed to the test.
        target = Path('/proc')/str(os.getpid())/'fd'/str(proc)
        if (target/'ns/mnt').stat().st_ino != record['namespace']:
            raise RuntimeError('PHP suite session expired.')
        namespaces = [('user', 'user'), ('mount', 'mnt'), ('pid', 'pid'), ('net', 'net'), ('ipc', 'ipc'), ('uts', 'uts')]
        args = ['/usr/bin/nsenter', '--preserve-credentials',
                *['--'+flag+'='+str(target/'ns'/ns) for flag, ns in namespaces],
                '--root='+str(target/'root'), '--wdns='+os.getcwd(), '--',
                '/usr/bin/setpriv', '--no-new-privs', '--bounding-set=-all',
                '--inh-caps=-all', '--ambient-caps=-all', '--', *argv]
        env = {key: os.environ[key] for key in record['pass_env'] if key in os.environ}
        env.update(FIXED_INPUTS, PATH='/usr/local/bin:/usr/bin:/bin', HOME='/tmp')
        return subprocess.run(args, env=env).returncode
    finally:
        os.close(proc)


if __name__ == '__main__':
    if sys.argv[1:] == ['image-id']:
        print(image_id())
        sys.exit(0)
    if sys.argv[1:2] == ['delegate'] and len(sys.argv) >= 3:
        os.environ['PHP_SUITE_CGROUP'] = str(grant_scope())
        os.execvpe(sys.argv[2], sys.argv[2:], os.environ)
    if len(sys.argv) < 4 or sys.argv[1] != 'enter':
        raise SystemExit('Usage: php_suite.py enter SESSION COMMAND [ARG ...]')
    sys.exit(enter(sys.argv[2], sys.argv[3:]))
