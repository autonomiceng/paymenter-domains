"""Admit installed lifecycles early, with room for ordinary native work."""
# MIT, Copyright (c) 2026 Autonomic Engineering.
from concurrent.futures import FIRST_COMPLETED, wait
import contextlib
import json
import math
from pathlib import Path

ORDER = ['lint', 'provider', 'contracts', 'runner', 'package', 'ui', 'native', 'mariadb']
LOCAL_BUDGET = Path(__file__).resolve().parent/'case_budget.py'
# About 85 s alone; parallel load pushed it past the 120 s native limit.
SLOW_NATIVE = {'native-paid-baseline-test.php', 'transfer-completion-test.php'}


def timeout(kind, test):
    """The wall limit in seconds of a command no case budget bounds."""
    slow = Path(test).name.startswith('test_installed_') or Path(test).name in SLOW_NATIVE
    return (3000 if kind == 'mariadb' else 300 if kind == 'native' and slow
            else 120 if kind == 'native' else 180 if kind == 'ui' else 60)


def installed(kind, argv):
    name = Path(argv[-1]).name
    return kind == 'native' and name.endswith('.py') and (
        name.startswith('test_installed_package') or name == 'test_installed_namesilo_enrollment.py')


# At most this many ordinary commands run beside a browser case, and only
# while every active case ceiling plus the controller reserve fits the scope.
BESIDE_UI = 4
CONTROLLER_RESERVE = 256*1024**2


def memory_ceiling(kind, env):
    """The memory cap the case budget gives one bounded command."""
    if (env.get('DOMAINS_TEST_CGROUP') and env.get('DOMAINS_TEST_BUDGET') == str(LOCAL_BUDGET)
            and env.get('DOMAINS_TEST_LIMITS') != 'wide'):
        return 512*1024**2
    return (768 if kind == 'ui' else 256)*1024**2


def scope_bytes(env):
    """The lowest memory limit on the delegated group or its ancestors, or None."""
    limits = []
    if group := env.get('DOMAINS_TEST_CGROUP'):
        for path in (Path(group), *Path(group).parents):
            with contextlib.suppress(OSError, ValueError):
                limits.append(int((path/'memory.max').read_text()))
    return min(limits, default=None)


def parallel(pool, commands, env, jobs, stopped, scheduling, command, record, submitted, *, wait_for=wait,
             retry=frozenset()):
    """Run commands on jobs workers; retry holds the indexes that failed in the timing receipt."""
    waiting, pending, available = list(range(len(commands))), {}, list(range(jobs))
    installed_limit = min(2, max(1, jobs-1))
    scope = scope_bytes(env)

    def browser(index):
        return commands[index][0] == 'ui'

    def alone(index):
        """Without a memory scope to admit it into, a heavy command gets the whole pool."""
        kind, argv = commands[index]
        return scope is None and kind == 'ui' or (
            not env.get('DOMAINS_TEST_CGROUP') and kind != 'lint' and argv[-1].endswith('.py')
            and Path(argv[-1]).name.startswith('test_installed_'))

    def admitted(index):
        running = [row for row, _ in pending.values()]
        if not running:
            return True
        if any(map(alone, [index, *running])):
            return False
        lifecycles = sum(installed(*commands[row]) for row in running)
        if installed(*commands[index]):
            return lifecycles < installed_limit and not any(map(browser, running))
        browsers = sum(map(browser, [index, *running]))
        return not browsers or (browsers == 1 and not lifecycles and len(running) <= BESIDE_UI and
                                CONTROLLER_RESERVE + sum(memory_ceiling(commands[row][0], env) for row in [index, *running]) <= scope)

    def choose():
        """The position of the next command to start, or None while it must wait."""
        browsing = any(browser(row) for row, _ in pending.values())
        # A known failure waiting behind the browser case runs before anything new.
        if browsing and retry.intersection(waiting):
            return None
        head = waiting[0]
        if admitted(head):
            return 0
        # Only ordinary native commands pass one that waits its turn: a lifecycle, or a second browser case.
        if alone(head) or not (installed(*commands[head]) or browsing and browser(head)):
            return None
        position = next((i for i, row in enumerate(waiting) if commands[row][0] == 'native' and not installed(*commands[row])), None)
        # Never pass a known failure in favour of a check that passed last time.
        if position is None or (retry.intersection(waiting) and waiting[position] not in retry):
            return None
        return position if admitted(waiting[position]) else None

    while pending or (waiting and not stopped.is_set()):
        while available and waiting and not stopped.is_set() and (position := choose()) is not None:
            with scheduling:
                if stopped.is_set():
                    break
                index, worker = waiting.pop(position), available.pop()
                future = pool.submit(command, index, worker)
                pending[future] = (index, worker)
                submitted[future] = index
        if not pending:
            break
        done, _ = wait_for(pending, timeout=.1, return_when=FIRST_COMPLETED)
        for future in done:
            index, worker = pending.pop(future)
            record(index, future.result())
            submitted.pop(future, None)
            available.append(worker)


def history(path):
    result = {}
    if path:
        for row in json.loads(Path(path).read_text())['results']:
            if row.get('cancelled'):
                continue
            seconds = float(row['seconds'])
            if not math.isfinite(seconds) or seconds < 0:
                raise ValueError('Invalid command duration in timing receipt.')
            result[(row['kind'], row['argv'][-1])] = (row['exit'] != 0 or not row['runtime_unchanged'], seconds)
    return result


def order_commands(commands, previous=None):
    previous = previous or {}
    def priority(item):
        index, (kind, argv) = item
        # Previous failures run first, shortest first, for quick feedback. Longer
        # passing commands start before shorter ones so short ones fill the
        # tail; a command without a timing may be long and starts first.
        failed, seconds = previous.get((kind, argv[-1]), (False, math.inf))
        return (ORDER.index(kind), not failed, not failed and not installed(kind, argv),
                seconds if failed else -seconds, index)
    return [command for _, command in sorted(enumerate(commands), key=priority)]


def known_failures(commands, previous):
    """Indexes of commands that failed in the timing receipt; nothing starts beside UI while one waits."""
    return frozenset(index for index, (kind, argv) in enumerate(commands) if previous.get((kind, argv[-1]), (False,))[0])
