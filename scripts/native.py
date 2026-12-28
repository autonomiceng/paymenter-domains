"""Verify a pinned read-only Paymenter dependency, then copy a disposable native fixture."""
# Adapted from Enom tests/paymenter-test-app.php and tests/enom-native-app.php; MIT.
# Copyright (c) 2026 Autonomic Engineering.
from contextlib import contextmanager
import hashlib
import io
import importlib.util
import json
import os
from pathlib import Path
import shutil
import stat
import subprocess
import tarfile
import tempfile
import threading
# Callers may load this helper by file path, outside the scripts import path.
_watch_spec = importlib.util.spec_from_file_location('domains_fixture_watch', Path(__file__).with_name('fixture_watch.py'))
_watch = importlib.util.module_from_spec(_watch_spec)
_watch_spec.loader.exec_module(_watch)
UnchangedTree = _watch.UnchangedTree
_suite_spec = importlib.util.spec_from_file_location('domains_php_suite', Path(__file__).with_name('php_suite.py'))
_suite = importlib.util.module_from_spec(_suite_spec)
_suite_spec.loader.exec_module(_suite)

_pin_spec = importlib.util.spec_from_file_location('domains_paymenter_pin', Path(__file__).with_name('paymenter_pin.py'))
_pin = importlib.util.module_from_spec(_pin_spec)
_pin_spec.loader.exec_module(_pin)
PIN = _pin.read()
COMMIT, ARCHIVE_SHA256, LOCK_SHA256 = PIN['PAYMENTER_COMMIT'], PIN['PAYMENTER_SOURCE_SHA256'], PIN['PAYMENTER_LOCK_SHA256']
APP = Path('.cache')/('paymenter-'+COMMIT)
# The AE Stripe commit whose published contracts native tests load. This line is the only AE pin.
AE_COMMIT = 'ed9d127425402f8947f09f445305c899a44f1029'
AE_HTTP = 'tests/Support/StripeHttp.php'
AE_FIX = ('move any stale .cache/ae-pair aside and run python3 scripts/bootstrap.py --download --only native, '
          'or set DOMAINS_TEST_AE to a checkout containing the pinned commit')


def hashes(root):
    result = {}

    buffer = memoryview(bytearray(64 * 1024))
    pending = [(root, '')] if root.is_dir() else []
    while pending:
        directory, prefix = pending.pop()
        with os.scandir(directory) as entries:
            for entry in entries:
                name = prefix + entry.name
                if entry.is_symlink():
                    raise ValueError('Dependency symlinks are not accepted.')
                if entry.is_dir(follow_symlinks=False):
                    pending.append((entry.path, name+'/'))
                elif entry.is_file(follow_symlinks=False):
                    digest = hashlib.sha256()
                    with open(entry.path, 'rb') as handle:
                        while size := handle.readinto(buffer):
                            digest.update(buffer[:size])
                    result[name] = digest.hexdigest()

    # Keep pathlib's component-wise ordering for relative paths from scandir.
    return {name: result[name] for name in sorted(result, key=lambda name: name.split('/'))}


# A complete run, whose receipt signs a release, admits every vendor file by its bytes in this
# runner process. A run of named tests may also start from the digests the host kept from an
# earlier run (keep_admission), never from a caller's: a file's kept digest is reused only while
# its full identity, device, inode, mode, size, mtime and ctime, is unchanged. Every write sets
# ctime, which no unprivileged process can set back, so a reused digest still names those bytes.
# Full inventory walks still reject links/additions/removals. Size and mtime detect writes,
# inode/device replacement. The digest cache key also keeps ctime, so a same-size write that
# restores mtime is hashed again. The in-flight check leaves ctime out: a chmod, chown or link
# elsewhere on a shared release tree changes it without changing a byte, and must not refuse
# another run's scan.
_VENDOR_ADMISSIONS = {}
_VENDOR_WATCHES = {}
_VENDOR_LOCK = threading.RLock()


def admitted_vendor_hashes(root, *, force=False):
    with _VENDOR_LOCK:
        key = str(root)
        record = _VENDOR_WATCHES.get(key)
        if not force and record is not None and record[0].unchanged():
            return dict(record[1])
        watch = UnchangedTree(root) if record is None else record[0]
        result = _vendor_inventory(root)
        _VENDOR_WATCHES[key] = watch, result
        return result


def _vendor_inventory(root):
    root = Path(root)
    if root.is_symlink():
        raise ValueError('Dependency symlinks are not accepted.')
    previous = _VENDOR_ADMISSIONS.get(str(root), {})
    admitted = {}
    result = {}
    pending = [(root, '')] if root.is_dir() else []

    def identity(st):
        return (st.st_dev, st.st_ino, st.st_mode, st.st_size, st.st_mtime_ns)

    while pending:
        directory, prefix = pending.pop()
        with os.scandir(directory) as entries:
            for entry in entries:
                name = prefix + entry.name
                if entry.is_symlink():
                    raise ValueError('Dependency symlinks are not accepted.')
                if entry.is_dir(follow_symlinks=False):
                    pending.append((entry.path, name+'/'))
                elif entry.is_file(follow_symlinks=False):
                    st = entry.stat(follow_symlinks=False)
                    stamp = identity(st)
                    key = stamp + (st.st_ctime_ns,)
                    cached = previous.get(name)
                    if cached is not None and cached[0] == key:
                        digest = cached[1]
                    else:
                        with open(entry.path, 'rb') as handle:
                            if identity(os.fstat(handle.fileno())) != stamp:
                                raise ValueError('Dependency changed during admission.')
                            digest = hashlib.file_digest(handle, 'sha256').hexdigest()
                            if identity(os.fstat(handle.fileno())) != stamp:
                                raise ValueError('Dependency changed during admission.')
                    admitted[name] = key, digest
                    result[name] = digest
    # Publish only after a complete successful inventory; no partial admission is trusted.
    _VENDOR_ADMISSIONS[str(root)] = admitted
    return result


@contextmanager
def keep_admission(root, kept, pending, *, reuse):
    """Within it, with REUSE, admit ROOT starting from the digests kept at KEPT. After it, write to PENDING what this
    process admitted, when that differs from KEPT, for the host to keep."""
    try:
        previous = {name: (tuple(entry[:6]), entry[6]) for name, entry in json.loads(Path(kept).read_text()).items()}
    except (OSError, ValueError, TypeError, IndexError, AttributeError):
        previous = {}
    if reuse:
        _VENDOR_ADMISSIONS.setdefault(str(root), previous)
    yield
    if (admitted := _VENDOR_ADMISSIONS.get(str(root))) is not None and admitted != previous:
        Path(pending).write_text(json.dumps({name: [*key, digest] for name, (key, digest) in admitted.items()}))


_FIXTURE_INDEXES = {}


def fixture_indexes(snapshot):
    # Admission snapshots are immutable for the run. Retain their identity with the indexes.
    cached = _FIXTURE_INDEXES.get(id(snapshot))
    if cached is None:
        files = {name: digest for name, digest in snapshot.items() if not name.startswith('vendor/')}
        vendor = {name[7:]: digest for name, digest in snapshot.items() if name.startswith('vendor/')}
        parents = {str(Path(name).parent) for name in files}
        ancestors = {str(parent) for name in parents for parent in (Path(name), *Path(name).parents)}
        cached = _FIXTURE_INDEXES[id(snapshot)] = (snapshot, files, vendor, ancestors)
    return cached[1:]


def verify(source, *, fixture_snapshot=None, shared_vendor=None, force_vendor=False):
    source = Path(source)
    if not source.is_absolute() or source.is_symlink() or source.resolve() != source or str(source).startswith('/var/www/'):
        raise ValueError('Use a canonical pristine development dependency.')
    for forbidden in ['.env', 'bootstrap/cache/config.php']:
        if (source/forbidden).exists() or (source/forbidden).is_symlink():
            raise ValueError('Installed environment or cached configuration refused.')
    if fixture_snapshot is not None:
        # Generated views, caches and installed extensions are fixture-local. Every
        # pristine file and the complete vendor tree must retain their original bytes.
        files, expected_vendor, relative_parents = fixture_indexes(fixture_snapshot)
        ancestors = (source/parent for parent in relative_parents)
        vendor_root = source/'vendor'
        if shared_vendor is not None:
            if not vendor_root.is_symlink() or vendor_root.resolve(strict=True) != Path(shared_vendor):
                raise ValueError('Fixture vendor link changed.')
            vendor_root = Path(shared_vendor)
        elif vendor_root.is_symlink():
            raise ValueError('Fixture dependency path is linked.')
        if any(parent.is_symlink() for parent in ancestors):
            raise ValueError('Fixture dependency path is linked.')
        for name, digest in files.items():
            path = os.path.join(source, name)
            try:
                mode = os.lstat(path).st_mode
            except (FileNotFoundError, NotADirectoryError):
                raise ValueError('Fixture dependency changed: '+name) from None
            if stat.S_ISLNK(mode):
                raise ValueError('Fixture dependency path is linked.')
            if not stat.S_ISREG(mode):
                raise ValueError('Fixture dependency changed: '+name)
            with open(path, 'rb') as handle:
                if hashlib.sha256(handle.read()).hexdigest() != digest:
                    raise ValueError('Fixture dependency changed: '+name)
        actual_vendor = admitted_vendor_hashes(vendor_root, force=force_vendor)
        if actual_vendor != expected_vendor:
            error = ValueError('Fixture vendor inventory changed.')
            error.changed_paths = sorted(name for name in actual_vendor.keys() | expected_vendor.keys()
                                         if actual_vendor.get(name) != expected_vendor.get(name))
            error.inventory_detail = dict(expected_files=len(expected_vendor), actual_files=len(actual_vendor),
                files=[dict(path=name, expected=expected_vendor.get(name), actual=actual_vendor.get(name))
                       for name in error.changed_paths[:100]])
            try:
                error.inventory_detail['read_only'] = bool(os.statvfs(vendor_root).f_flag & os.ST_RDONLY)
            except OSError:
                error.inventory_detail['read_only'] = None
            raise error
        return {}, fixture_snapshot
    archive_path = source/'.paymenter-source.tar'
    if archive_path.is_symlink() or not archive_path.is_file():
        raise ValueError('Pinned Paymenter release archive is required.')
    archive = archive_path.read_bytes()
    if hashlib.sha256(archive).hexdigest() != ARCHIVE_SHA256:
        raise ValueError('Pinned Paymenter release archive mismatch.')
    members = {}
    with tarfile.open(fileobj=io.BytesIO(archive)) as package:
        for entry in package:
            if entry.isdir():
                continue
            name = Path(entry.name)
            if (not entry.isfile() or name.is_absolute() or '..' in name.parts
                    or len(name.parts) < 2 or name.parts[0] != 'Paymenter-'+COMMIT):
                raise ValueError('Unexpected upstream archive member.')
            relative = Path(*name.parts[1:]).as_posix()
            payload = package.extractfile(entry).read()
            path = source/relative
            if path.is_symlink() or not path.is_file() or any(
                parent.is_symlink() for parent in path.parents if parent != source
            ):
                raise ValueError('Pristine dependency file missing or linked: '+relative)
            if path.read_bytes() != payload:
                raise ValueError('Pristine dependency changed: '+relative)
            members[relative] = payload
    if hashlib.sha256(members['composer.lock']).hexdigest() != LOCK_SHA256:
        raise ValueError('Pinned dependency lockfile mismatch.')
    for name in ['vendor/autoload.php', 'vendor/composer/installed.json', 'bootstrap/app.php']:
        if not (source/name).is_file():
            raise ValueError('Pristine dependency with vendor is required.')
    locked = json.loads(members['composer.lock'])
    expected = {p['name']: p for p in locked['packages'] + locked['packages-dev']}
    try:
        actual = {p['name']: p for p in json.loads((source/'vendor/composer/installed.json').read_text())['packages']}
        if any(not isinstance(p.get('dist', {}), dict) or not isinstance(p['version'], str) for p in actual.values()):
            raise ValueError('Malformed installed package metadata.')
    except (KeyError, TypeError, AttributeError) as error:
        raise ValueError('Malformed installed package metadata.') from error
    if expected.keys() != actual.keys() or any(
        expected[n]['version'] != actual[n]['version'] or expected[n].get('dist', {}).get('reference') != actual[n].get('dist', {}).get('reference')
        for n in expected
    ):
        raise ValueError('Installed dependencies do not match the pinned lock.')
    snapshot = {name: hashlib.sha256((source/name).read_bytes()).hexdigest() for name in members}
    snapshot.update({'vendor/'+name: digest for name, digest in admitted_vendor_hashes(source/'vendor', force=True).items()})
    return members, snapshot


def prepare(source, destination, *, share_vendor=False):
    members, before = verify(source)
    destination.mkdir(mode=0o700)
    for name, payload in members.items():
        path = destination / name
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_bytes(payload)
    if share_vendor:
        # Focused serial native tests only read Composer's pinned dependencies.
        # Keep verifying the complete source/vendor inventory before and after the
        # run, but avoid another 27,000-file copy (including development tools).
        (destination / "vendor").symlink_to(
            Path(source) / "vendor", target_is_directory=True
        )
    else:
        shutil.copytree(Path(source) / "vendor", destination / "vendor")
    # Discard upstream cache placeholders; all generated app files belong to this fixture.
    shutil.rmtree(destination / "bootstrap/cache", ignore_errors=True)
    for area in [
        "bootstrap/cache",
        "storage/framework/cache",
        "storage/framework/sessions",
        "storage/framework/views",
        "storage/logs",
    ]:
        (destination / area).mkdir(parents=True, exist_ok=True)
    (destination / ".domains-fixture.json").write_text(
        json.dumps({"commit": COMMIT, "composer_lock_sha256": LOCK_SHA256})
    )
    # The copy writes the verified archive bytes. Every caller verifies the source against BEFORE again after its
    # run, which also catches a change made while copying, so a second full verification here only repeats that.
    return before


def git_tree(directory):
    """Git's tree identity of regular files, so exported bytes prove the commit they came from."""
    entries = {}
    for entry in os.scandir(directory):
        if entry.is_symlink() or not (entry.is_dir() or entry.is_file()):
            raise ValueError('Linked or special AE source entry: '+entry.path)
        name = entry.name.encode()
        if entry.is_dir():
            entries[name+b'/'] = b'40000 '+name+b'\0'+bytes.fromhex(git_tree(entry.path))
        else:
            data = Path(entry.path).read_bytes()
            mode = b'100755' if entry.stat().st_mode & 0o100 else b'100644'
            entries[name] = mode+b' '+name+b'\0'+hashlib.sha1(b'blob %d\0' % len(data)+data).digest()
    body = b''.join(entries[key] for key in sorted(entries))
    return hashlib.sha1(b'tree %d\0' % len(body)+body).hexdigest()


def ae_source(root, checkout=None):
    """Return None only for an absent partner. A supplied checkout or export must verify."""
    pair = Path(root)/'.cache/ae-pair'
    checkout = checkout or os.environ.get('DOMAINS_TEST_AE')
    if not pair.exists() and not pair.is_symlink():
        if not checkout:
            return None
        def git(*args):
            return subprocess.run(['git', '-C', checkout, *args], check=True, capture_output=True, timeout=60,
                                  env=dict(_suite.host_environment(), GIT_NO_LAZY_FETCH='1')).stdout
        try:
            archive = git('archive', '--format=tar', AE_COMMIT, 'extension/AeStripe', AE_HTTP)
            tree = git('rev-parse', AE_COMMIT+':extension/AeStripe').decode().strip()
            pin = _pin.parse(git('show', AE_COMMIT+':paymenter.version').decode())['PAYMENTER_COMMIT']
        except (OSError, subprocess.SubprocessError) as error:
            raise ValueError('Cannot export AE '+AE_COMMIT+' from DOMAINS_TEST_AE='+checkout+': '+AE_FIX+'.') from error
        pair.parent.mkdir(exist_ok=True)
        staging = Path(tempfile.mkdtemp(prefix='ae-pair.', dir=pair.parent))
        with tarfile.open(fileobj=io.BytesIO(archive)) as package:
            package.extractall(staging, filter='data')
        http_digest = hashlib.sha256((staging/AE_HTTP).read_bytes()).hexdigest()
        (staging/'manifest.json').write_text(json.dumps(dict(ae_sha=AE_COMMIT, ae_tree=tree,
            ae_http_sha256=http_digest, paymenter_pin=pin), sort_keys=True)+'\n')
        staging.rename(pair)
    try:
        if pair.is_symlink() or pair.resolve() != pair.absolute():
            raise ValueError('linked export')
        manifest = json.loads((pair/'manifest.json').read_text())
        tree = git_tree(pair/'extension/AeStripe')
        http = pair/AE_HTTP
        if http.resolve() != http.absolute() or not http.is_file():
            raise ValueError('regular AE HTTP fake required')
        http_digest = hashlib.sha256(http.read_bytes()).hexdigest()
    except (OSError, ValueError) as error:
        raise ValueError('Native tests need AE Stripe '+AE_COMMIT+' in '+str(pair)+': '+AE_FIX+'.') from error
    if (manifest.get('ae_sha') != AE_COMMIT or manifest.get('paymenter_pin') != COMMIT or manifest.get('ae_tree') != tree
            or manifest.get('ae_http_sha256') != http_digest):
        raise ValueError(str(pair)+' holds AE '+str(manifest.get('ae_sha'))+', not the tree of pinned AE '+AE_COMMIT+': '+AE_FIX+'.')
    return manifest
