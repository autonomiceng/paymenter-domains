"""Run a command that can write only inside its case root.

--nested keeps CAP_SETFCAP, which a command needs only to confine another command (the runner's own tests).
--hide-siblings makes the rest of the case root's parent directory inaccessible, and shows the case root to the command
at that directory's COMMAND_CASE, so every command sees the same paths and can share one opcode cache.
--app DIR shows the shared app DIR at the case root's COMMAND_APP; what the command changes there stays in its case root.
--writable DIR keeps one more directory writable, such as a delegated cgroup subtree."""
# MIT, Copyright (c) 2026 Autonomic Engineering.
import argparse
import ctypes
import errno
import os
import re
import sys

MS_BIND, MS_REC, MS_NOSUID, MS_NODEV = 0x1000, 0x4000, 0x2, 0x4
MOUNT_ATTR_RDONLY, AT_RECURSIVE, AT_FDCWD, SYS_MOUNT_SETATTR = 0x1, 0x8000, -100, 442
PR_CAPBSET_DROP, CAP_SETFCAP, CAPABILITY_VERSION_3 = 24, 31, 0x20080522
# Kernel views that hold no files a later command could read. Cgroup mounts under /sys still become read-only, so a
# command cannot change the suite's or a sibling's limits.
KERNEL = ('/proc', '/sys')
COMMAND_CASE, COMMAND_APP = 'domains-case-command', 'paymenter'
# Where the command's changes to a shared app are kept, beside the app in its case root.
APP_CHANGES, APP_WORK = 'app-changes', 'app-work'
LIBC = ctypes.CDLL(None, use_errno=True)


class MountAttr(ctypes.Structure):
    _fields_ = [(name, ctypes.c_uint64) for name in ('attr_set', 'attr_clr', 'propagation', 'userns_fd')]


class CapabilityHeader(ctypes.Structure):
    _fields_ = [('version', ctypes.c_uint32), ('pid', ctypes.c_int)]


class CapabilitySets(ctypes.Structure):
    _fields_ = [(name, ctypes.c_uint32) for name in ('effective', 'permitted', 'inheritable')]


def checked(result: int, action: str, path: str) -> None:
    if result != 0:
        error = ctypes.get_errno()
        raise OSError(error, f'{action} {path}: {os.strerror(error)}')


def mount(source: str, target: str, kind: str | None, flags: int, data: str | None = None) -> None:
    encode = lambda value: None if value is None else os.fsencode(value)
    checked(LIBC.mount(encode(source), encode(target), encode(kind), ctypes.c_ulong(flags), encode(data)), 'mount', target)


def read_only(path: str, value: bool, *, recursive: bool = False) -> None:
    attr = MountAttr(attr_set=MOUNT_ATTR_RDONLY if value else 0, attr_clr=0 if value else MOUNT_ATTR_RDONLY)
    checked(LIBC.syscall(SYS_MOUNT_SETATTR, AT_FDCWD, os.fsencode(path), AT_RECURSIVE if recursive else 0,
                         ctypes.byref(attr), ctypes.sizeof(attr)), 'mount_setattr', path)


def effective_capabilities() -> int:
    with open('/proc/self/status') as status:
        return next(int(line.split()[1], 16) for line in status if line.startswith('CapEff:'))


def clear_capability(capability: int) -> None:
    """Remove CAPABILITY from the effective, permitted and inheritable sets; the kernel clears it from the ambient
    set with them."""
    header, sets = CapabilityHeader(CAPABILITY_VERSION_3, 0), (CapabilitySets*2)()
    checked(LIBC.capget(ctypes.byref(header), sets), 'capget', str(capability))
    word, mask = sets[capability // 32], ~(1 << capability % 32) & 0xffffffff
    for name in ('effective', 'permitted', 'inheritable'):
        setattr(word, name, getattr(word, name) & mask)
    checked(LIBC.capset(ctypes.byref(header), sets), 'capset', str(capability))


def writable_mounts() -> list[str]:
    """Writable mount points outside the kernel views, and every writable cgroup mount, from this namespace's mount
    table."""
    found = []
    with open('/proc/self/mountinfo') as table:
        for line in table:
            head, tail = line.split(' - ')
            fields = head.split()
            point = re.sub(r'\\([0-7]{3})', lambda escape: chr(int(escape[1], 8)), fields[4])
            kernel = any(point == top or point.startswith(top+'/') for top in KERNEL)
            if 'rw' in fields[5].split(',') and (not kernel or tail.split()[0] in ('cgroup', 'cgroup2')):
                found.append(point)
    return found


def writable_bind(source: str, target: str) -> None:
    mount(source, target, None, MS_BIND | MS_REC)
    read_only(target, False, recursive=True)


def bind_case(root: str, *, hide_siblings: bool) -> str:
    """Make ROOT writable and return the path where the command sees it."""
    if not hide_siblings:
        writable_bind(root, root)
        return root
    cases = os.path.dirname(root)
    visible = os.path.join(cases, COMMAND_CASE)
    directory = os.open(root, os.O_PATH | os.O_DIRECTORY)
    try:
        # Cover the whole directory so cases created later are hidden too.
        mount('tmpfs', cases, 'tmpfs', MS_NOSUID | MS_NODEV, 'mode=0700')
        os.mkdir(visible, mode=0o700)
        writable_bind(f'/proc/self/fd/{directory}', visible)
        read_only(cases, True)
    finally:
        os.close(directory)
    for name, value in os.environ.items():
        if value == root or value.startswith(root+'/'):
            os.environ[name] = visible+value[len(root):]
    return visible


def share_app(app: str, root: str) -> None:
    changes, work, target = (os.path.join(root, name) for name in (APP_CHANGES, APP_WORK, COMMAND_APP))
    for path in (changes, work, target):
        os.mkdir(path, mode=0o700)
    mount('overlay', target, 'overlay', MS_NOSUID | MS_NODEV,
          f'lowerdir={app},upperdir={changes},workdir={work},userxattr')


def confine(root: str, *, nested: bool, hide_siblings: bool = False, app: str | None = None,
            writable: list[str] | None = None) -> None:
    """In new user and mount namespaces with this identity and these capabilities: every other mount read-only,
    and a private /dev/shm. Only a NESTED command keeps CAP_SETFCAP; only the WRITABLE directories stay writable."""
    uid, gid, kept = os.geteuid(), os.getegid(), effective_capabilities()
    if not nested:
        kept &= ~(1 << CAP_SETFCAP)
    os.unshare(os.CLONE_NEWUSER | os.CLONE_NEWNS)
    for name, value in (('setgroups', 'deny'), ('uid_map', f'{uid} {uid} 1'), ('gid_map', f'{gid} {gid} 1')):
        with open('/proc/self/'+name, 'w') as control:
            control.write(value)
    for point in writable_mounts():
        try:
            read_only(point, True)
        except OSError as error:
            # The command cannot reach a mount point that this process cannot reach either.
            if error.errno not in (errno.ENOENT, errno.EACCES):
                raise
    if os.path.isdir('/dev/shm'):
        mount('tmpfs', '/dev/shm', 'tmpfs', MS_NOSUID | MS_NODEV, 'mode=1777')
    visible = bind_case(root, hide_siblings=hide_siblings)
    if app:
        share_app(app, visible)
    for directory in writable or []:
        writable_bind(directory, directory)
    os.chdir(os.getcwd())
    # The new namespace grants every capability; the command keeps only those it had, so it cannot undo the mounts.
    with open('/proc/sys/kernel/cap_last_cap') as last:
        for capability in range(int(last.read())+1):
            if not kept >> capability & 1:
                checked(LIBC.prctl(PR_CAPBSET_DROP, capability, 0, 0, 0), 'drop capability', str(capability))
    if not nested:
        clear_capability(CAP_SETFCAP)


if __name__ == '__main__':
    parser = argparse.ArgumentParser(allow_abbrev=False)
    parser.add_argument('--nested', action='store_true')
    parser.add_argument('--hide-siblings', action='store_true')
    parser.add_argument('--app')
    parser.add_argument('--writable', action='append')
    parser.add_argument('root')
    parser.add_argument('command', nargs='+')
    args = parser.parse_args()
    if not all(map(os.path.isabs, (args.root, args.app or '/', *(args.writable or [])))):
        parser.error('Directories must be absolute.')
    confine(args.root, nested=args.nested, hide_siblings=args.hide_siblings, app=args.app, writable=args.writable)
    os.execvp(args.command[0], args.command)
