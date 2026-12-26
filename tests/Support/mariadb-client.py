"""Enter the fixture-only filesystem before execing the MariaDB PHP client."""
# MIT, Copyright (c) 2026 Autonomic Engineering.
import os
from pathlib import Path
import sys

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT/'scripts'))
from confine import LIBC, MS_BIND, MS_NODEV, MS_NOSUID, PR_CAPBSET_DROP, checked, mount, read_only

PR_SET_NO_NEW_PRIVS = 38
# A caller-supplied PHP launcher uses /bin/sh and host shared libraries. Expose neither the host /etc nor /proc.
HOST_RUNTIME = ('/bin/sh', '/lib', '/lib64', '/usr/lib', '/usr/lib64', '/usr/share/zoneinfo')


def expose(view, source, *, writable=False, at=None):
    target = view/(at or source.relative_to('/'))
    if source.is_dir():
        target.mkdir(parents=True, exist_ok=True)
    else:
        target.parent.mkdir(parents=True, exist_ok=True)
        target.touch()
    # A nonrecursive bind leaves any nested mounts in the host view.
    mount(str(source), str(target), None, MS_BIND)
    if not writable:
        read_only(str(target), True)


def launch(view, image, vendor, writable, argv):
    php = Path(argv[0])
    mount('tmpfs', str(view), 'tmpfs', MS_NOSUID | MS_NODEV, 'mode=0700')
    if image:
        # Use the image's loader, libraries and CLI module list together. No host PHP or matching libc required.
        for path in ('usr/lib', 'usr/lib64', 'usr/share/zoneinfo', 'etc/php/8.4'):
            expose(view, image/path, at=path)
        for path in ('lib', 'lib64'):
            (view/path).symlink_to('usr/'+path)
        os.environ['PHP_INI_SCAN_DIR'] = '/etc/php/8.4/cli/conf.d'
    else:
        for name in HOST_RUNTIME:
            if (source := Path(name)).exists():
                expose(view, source)
        runtime = php.parent/'runtime'
        if runtime.is_dir() and not runtime.is_symlink():
            expose(view, runtime)
    for source in (ROOT/'tests', ROOT/'Domains', php, Path('/dev/null'), Path('/dev/urandom')):
        expose(view, source)
    # Money fixtures read AE's contract from the pinned export that scripts/native.py ae_source verified, read only.
    if (pair := ROOT/'.cache/ae-pair').is_dir() and not pair.is_symlink():
        expose(view, pair)
    for path in writable:
        expose(view, path, writable=True)
        # Show the verified release's dependencies, read only, at the app's own path: Composer's class map is relative to it.
        if vendor and (path/'vendor').is_dir():
            mount(str(vendor), str(view/(path/'vendor').relative_to('/')), None, MS_BIND)
            read_only(str(view/(path/'vendor').relative_to('/')), True)
    if socket := os.environ.get('DB_SOCKET'):
        if not Path(socket).is_socket():
            raise ValueError('Expected the owned MariaDB socket.')
        expose(view, Path(socket))

    # Namespace root sets up the view. The exec keeps the pipes but drops namespace capabilities.
    with open('/proc/sys/kernel/cap_last_cap') as last:
        for capability in range(int(last.read())+1):
            checked(LIBC.prctl(PR_CAPBSET_DROP, capability, 0, 0, 0), 'drop capability', str(capability))
    checked(LIBC.prctl(PR_SET_NO_NEW_PRIVS, 1, 0, 0, 0), 'set no-new-privileges', str(php))
    os.chroot(view)
    os.chdir(ROOT)
    os.execv(php, argv)


if __name__ == '__main__':
    separator = sys.argv.index('--')
    view, image, vendor, *writable = sys.argv[1:separator]
    launch(Path(view), image and Path(image), vendor and Path(vendor), map(Path, writable), sys.argv[separator+1:])
