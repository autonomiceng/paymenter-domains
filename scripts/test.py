#!/usr/bin/env python3
"""Run registered offline suites with pinned PHP and optional pristine native fixture."""
# Adapted from Paymenter Enom scripts/test.py; MIT, Copyright (c) 2026 Autonomic Engineering.
import argparse
import contextlib
from contextlib import contextmanager
from concurrent.futures import FIRST_COMPLETED, ThreadPoolExecutor, wait
import fnmatch
import json
import os
from pathlib import Path
import re
import shutil
import signal
import subprocess
import sys
import tempfile
import threading
import time
import php_suite
from php_suite import runtime as prepare
import mariadb_server
import native
import test_workers
import test_scheduling
from test_scheduling import ORDER, history, order_commands

ROOT = Path(__file__).resolve().parents[1]
SUPERVISOR = Path(__file__).with_name('process_supervisor.py')
CATEGORIES = ['lint', 'provider', 'contracts', 'native', 'ui', 'runner', 'package', 'mariadb']
# Suites that run in the pristine native fixture, so they need PAYMENTER_TEST_APP.
FIXTURE_SUITES = {'native', 'ui'}
# The ui suite drives an existing Playwright and Chromium, which the clean environment would hide.
BROWSER_ENV = ['NODE_PATH', 'CHROME_BIN', 'PLAYWRIGHT_BROWSERS_PATH']
# Tests named for a category must be listed there, so they never fall back to native.
NAMED = [('mariadb', 'tests/test_*_mariadb.py'), ('runner', 'tests/test_runner*.py'), ('package', 'tests/test_package*.py')]
WORKER_MEMORY_MIB = 1024

def kill_tree(pid):
    """Freeze parents before discovering children, including detached sessions."""
    owned, pending, stopped = set(), [pid], False
    try:
        with contextlib.suppress(ProcessLookupError):
            os.killpg(pid, signal.SIGSTOP)
            stopped = True
        while pending:
            current = pending.pop()
            if current in owned:
                continue
            try:
                os.kill(current, signal.SIGSTOP)
            except ProcessLookupError:
                continue
            owned.add(current)
            # A child may have been created by any thread in this process.
            for path in Path(f'/proc/{current}/task').glob('*/children'):
                try:
                    pending.extend(int(child) for child in path.read_text().split())
                except FileNotFoundError:
                    pass
    finally:
        for current in owned:
            with contextlib.suppress(ProcessLookupError):
                os.kill(current, signal.SIGKILL)
        with contextlib.suppress(ProcessLookupError):
            os.killpg(pid, signal.SIGKILL)
    return stopped or bool(owned)

class Processes:
    """Cancel registered trees, including children racing with cancellation."""
    def __init__(self):
        self.lock = threading.Lock()
        self.stopped = False
        self.running = {}
        self.cancelled = set()
        self.watchdogs = {}

    def kill(self, index, process):
        if index in self.cancelled or process.poll() is not None:
            return
        self.cancelled.add(index)
        try:
            os.kill(process.pid, signal.SIGTERM)
        except ProcessLookupError:
            return
        # Keep the adopting supervisor alive to drain/reap descendants. This is
        # only an escalation if its own bounded cleanup does not return.
        def escalate():
            if process.poll() is None:
                kill_tree(process.pid)
        watchdog = threading.Timer(5, escalate)
        watchdog.daemon = True
        self.watchdogs[index] = watchdog
        watchdog.start()

    def register(self, index, process):
        with self.lock:
            self.running[index] = process
            if self.stopped:
                self.kill(index, process)

    def unregister(self, index):
        with self.lock:
            self.running.pop(index, None)
            watchdog = self.watchdogs.pop(index, None)
            if watchdog:
                watchdog.cancel()

    def cancel(self):
        with self.lock:
            self.stopped = True
            for index, process in self.running.items():
                self.kill(index, process)

def cgroup_headroom_mib(group):
    """Return a cgroup v2 group's memory headroom, or None if unlimited or unreadable."""
    try:
        limit = (group/'memory.max').read_text().strip()
        if limit == 'max':
            return None
        used = int((group/'memory.current').read_text())
        try:
            stat = (group/'memory.stat').read_text().splitlines()
        except OSError:
            stat = []
        # Inactive file cache counts in memory.current but the kernel reclaims it first.
        cache = next((int(line.split()[1]) for line in stat if line.startswith('inactive_file ')), 0)
        return max(0, int(limit)-used+cache)//(1024*1024)
    except (OSError, ValueError, IndexError):
        return None

def cgroup_parts(path):
    parts = [part for part in path.split('/') if part]
    return None if '..' in parts else parts

def mountinfo_path(field):
    # mountinfo escapes space, tab, newline and backslash as three octal digits.
    return re.sub(r'\\([0-7]{3})', lambda escape: chr(int(escape.group(1), 8)), field)

def cgroup_ancestry(cgroup, membership, mountinfo):
    """Return the process's cgroup v2 directory and its ancestors, leaf first.

    Membership is relative to the cgroup namespace root; mountinfo gives the subtree mounted at cgroup.
    If membership cannot be mapped under the mount, only the mount root is returned."""
    mounted = '/'
    try:
        for line in mountinfo.read_text().splitlines():
            fields, _, filesystem = line.partition(' - ')
            fields = fields.split()
            if filesystem.split()[:1] == ['cgroup2'] and len(fields) > 4 and mountinfo_path(fields[4]) == str(cgroup):
                mounted = mountinfo_path(fields[3])
    except OSError:
        pass
    try:
        member = next(line[3:] for line in membership.read_text().splitlines() if line.startswith('0::'))
    except (OSError, StopIteration):
        member = '/'
    root, parts = cgroup_parts(mounted), cgroup_parts(member)
    if root is None or parts is None or parts[:len(root)] != root:
        parts = []
    else:
        parts = parts[len(root):]
    return [cgroup.joinpath(*parts[:depth]) for depth in range(len(parts), -1, -1)]

def available_memory_mib(meminfo=Path('/proc/meminfo'), cgroup=Path('/sys/fs/cgroup'),
                         membership=Path('/proc/self/cgroup'), mountinfo=Path('/proc/self/mountinfo')):
    available = next(int(line.split()[1])//1024 for line in meminfo.read_text().splitlines()
                     if line.startswith('MemAvailable:'))
    # MemAvailable ignores cgroup v2 limits. A limit on the runner's group or any ancestor
    # applies, so take the lowest headroom along that path; unlimited or unreadable groups add none.
    limits = [headroom for headroom in map(cgroup_headroom_mib, cgroup_ancestry(cgroup, membership, mountinfo))
              if headroom is not None]
    return min([available, *limits])

def bounded_jobs(requested, memory_mib, *, explicit=False):
    if os.environ.get('DOMAINS_TEST_CGROUP'):
        # Native process trees measured below 192 MiB. The enclosing scope still caps
        # all workers and the controller together; individual cases retain their own caps.
        fitting = min(10, memory_mib // 192)
        if requested > fitting:
            raise ValueError('Requested workers exceed the per-test memory reservation.')
        return requested
    if memory_mib < WORKER_MEMORY_MIB:
        raise ValueError('Memory budget must reserve at least 1024 MiB per worker.')
    # Serial runs cannot reduce concurrency further; preserve small-host support.
    if requested == 1:
        return 1
    # Reserve one GiB per worker and leave another GiB for the host. Installed
    # package commands retain their exclusive barrier and their own memory gate.
    budget = min(memory_mib, available_memory_mib()-1024)
    fitting = max(1, budget//WORKER_MEMORY_MIB)
    if explicit and requested > fitting:
        raise ValueError(f'Requested {requested} workers, but only {fitting} worker(s) fit the memory budget and host reserve.')
    return min(requested, fitting)

def git_tree():
    """Return (tree, reason): the HEAD tree only for a clean checkout rooted here."""
    def git(*args):
        output = subprocess.run(['git', *args], cwd=ROOT, capture_output=True, check=True, timeout=30, env=php_suite.host_environment()).stdout
        return os.fsdecode(output).strip()
    try:
        if Path(git('rev-parse', '--show-toplevel')).resolve() != ROOT.resolve():
            return None, 'not a Git checkout'
        if git('status', '--porcelain=v1', '--untracked-files=all', '--ignore-submodules=none'):
            return None, 'uncommitted changes'
        return git('rev-parse', '--verify', 'HEAD^{tree}'), None
    except (OSError, subprocess.SubprocessError):
        return None, 'not a Git checkout'

def unchanged_tree(checkout):
    """The tree is evidence only when the same clean checkout held before and after."""
    tree, tree_error = checkout
    if tree is None:
        return tree, tree_error
    after, after_error = git_tree()
    return (tree, None) if after == tree else (None, after_error or 'checkout changed during the run')

def hashes():
    return native.hashes(ROOT/'Domains')

def manifest():
    """Return every category's tests; a discovered test not listed in suites.json is native."""
    listed = json.loads((ROOT/'tests/suites.json').read_text())
    if set(listed) != set(CATEGORIES)-{'lint', 'native'}:
        raise ValueError('Suite categories are incomplete.')
    paths = [p for names in listed.values() for p in names]
    discovered = {str(p.relative_to(ROOT)) for pattern in ['*-test.php', 'test_*.py', '*-test.cjs']
                  for p in (ROOT/'tests').rglob(pattern)}
    if any(p.endswith('.cjs') for p in discovered):
        raise ValueError('JavaScript runner is not implemented.')
    if len(paths) != len(set(paths)) or not set(paths) <= discovered:
        raise ValueError('Missing or duplicate suite.')
    native = sorted(discovered - set(paths))
    for kind, pattern in NAMED:
        if misplaced := [p for p in native if fnmatch.fnmatch(p, pattern)]:
            raise ValueError(f'Register {", ".join(misplaced)} in the {kind} suite.')
    suites = {kind: native if kind == 'native' else listed[kind] for kind in CATEGORIES if kind != 'lint'}
    if not any(suites.values()):
        raise ValueError('No registered suite.')
    return suites

def shutdown(process, graceful, *, supervised):
    graceful = max(graceful, 1) if supervised else graceful
    if graceful:
        try:
            # The supervisor forwards TERM exactly once to each descendant;
            # signalling its group as well could interrupt a finally block twice.
            if supervised:
                os.kill(process.pid, signal.SIGTERM)
            else:
                os.killpg(process.pid, signal.SIGTERM)
        except ProcessLookupError:
            pass
        try:
            stdout, stderr = process.communicate(timeout=graceful+3 if supervised else graceful)
            with contextlib.suppress(ProcessLookupError):
                os.killpg(process.pid, signal.SIGKILL)
            return stdout, stderr
        except subprocess.TimeoutExpired:
            pass
    if supervised:
        kill_tree(process.pid)
    else:
        with contextlib.suppress(ProcessLookupError):
            os.killpg(process.pid, signal.SIGKILL)
    try:
        return process.communicate(timeout=1)
    except subprocess.TimeoutExpired as drain:
        return drain.output or b'', drain.stderr or b''

def execute(argv, *, cwd, env, timeout=60, graceful=0, processes=None, index=None, rss_path=None, supervised=False):
    if rss_path is not None:
        supervised = True
        argv = [sys.executable, str(SUPERVISOR), '--grace-seconds', str(max(graceful, 1)),
                '--rss', str(rss_path), '--', *argv]
    with subprocess.Popen(argv, cwd=cwd, env=env, stdout=subprocess.PIPE, stderr=subprocess.PIPE,
                          start_new_session=True) as process:
        if processes is not None:
            processes.register(index, process)
        try:
            stdout, stderr = process.communicate(timeout=timeout)
            return stdout, stderr, process.returncode, False
        except subprocess.TimeoutExpired:
            stdout, stderr = shutdown(process, graceful, supervised=supervised)
            return stdout, stderr, 124, True
        except BaseException as error:
            error.captured_output = shutdown(process, graceful, supervised=supervised)
            raise
        finally:
            if processes is not None:
                processes.unregister(index)

@contextmanager
def timing(name, timings):
    started = time.monotonic()
    try:
        yield
    finally:
        timings[name] = time.monotonic() - started
        print(json.dumps({'timing': 'stage', 'stage': name, 'seconds': timings[name]}), flush=True)

@contextmanager
def cancel_on_error(processes):
    try:
        yield
    except BaseException:
        processes.cancel()
        raise

def run(commands, env, output, selected, suites, dependency=None, *, jobs=1, workers=None, worker_check=None, timings=None, only=None,
        fail_fast=False, requested_jobs=None, memory_mib=None, jobs_explicit=False, lint_base=None, checkout=None, coverage=None, ae_stripe=None, retry=frozenset(), docker_daemon=None):
    started_run = time.monotonic()
    image = os.environ.get('PHP_SUITE_IMAGE') if selected != ['mariadb'] else None
    php_version, php_packages = php_suite.installed_versions() if image else (None, {})
    # main() captures the checkout before setup; direct callers record no tree.
    checkout = (None, 'not recorded') if checkout is None else checkout
    timings = {} if timings is None else timings
    jobs = 1 if any(kind == 'mariadb' for kind, _ in commands) else jobs
    completed, attempted, submitted = {}, {}, {}
    captured, outputs_saved = {}, set()
    cases = output/'cases'
    with timing('runtime_snapshot', timings):
        before = hashes()
        fingerprint = runtime_fingerprint() if jobs > 1 else None
        worker_checks = [worker_check] if worker_check else []
        if (env or {}).get('PAYMENTER_TEST_FIXTURE'):
            worker_checks.append(test_workers.pristine_fixture_check(env, dependency[1] if dependency else None))
    stopped, scheduling = threading.Event(), threading.Lock()
    processes, failures = Processes(), []

    def stop(index):
        with scheduling:
            if index not in failures:
                failures.append(index)
            if fail_fast:
                stopped.set()
                processes.cancel()

    def command(index, worker):
        kind, argv = commands[index]
        started = time.monotonic()
        attempted[index] = (kind, argv, started, worker)
        timeout = test_scheduling.timeout(kind, argv[-1])
        bounded = bool((env or {}).get('DOMAINS_TEST_CGROUP'))
        phased = bounded and test_workers.installed_phases(argv[-1])
        local_budget = bounded and env.get('DOMAINS_TEST_BUDGET') == str(ROOT/'scripts/case_budget.py')
        resource_receipt = output / f'{index:04d}.resources.json'
        # Browser cases include Chromium, Node and the PHP server.
        test_limits = dict(wall_seconds=60 if Path(argv[-1]).name in {'native-paid-baseline-test.php', 'renewal-safety-test.php', 'staff-release-parity-test.php'} else 30 if kind in ('ui', 'native', 'runner') else 10,
                           memory_bytes=test_scheduling.memory_ceiling(kind, env or {}))
        if local_budget and env.get('DOMAINS_TEST_LIMITS') != 'wide':
            test_limits['wall_seconds'] = min(65, timeout)
        syntax_lint = kind == 'lint' and len(argv) >= 3 and argv[1] == '-l'
        case_budget = bounded and not phased
        owns_descendants = case_budget and local_budget
        rss_path = None if syntax_lint or owns_descendants else output/f'{index:03d}.rss.txt'
        interrupted = None
        stdout, stderr = b'', b''
        try:
            source_env = workers[worker] if workers else env
            # Syntax parsing never boots or modifies an application fixture.
            pure = kind in ('lint', 'provider', 'contracts', 'package', 'runner')
            if pure and source_env:
                source_env = {key: value for key, value in source_env.items() if key not in ('PAYMENTER_TEST_FIXTURE', 'DOMAINS_TEST_OPCODES')}
            keep = test_workers.MARIADB_HOST_PATHS if kind == 'mariadb' else frozenset()
            with test_workers.command_environment(source_env or {}, cases, keep=keep) as (case, child), \
                    test_workers.delegated_subtree(child, phased) as (child, subtree):
                test = argv if kind == 'mariadb' else test_workers.confined(
                    argv, case, nested=argv[-1] in test_workers.NESTED, hide_siblings=True,
                    app=(source_env or {}).get('PAYMENTER_TEST_FIXTURE'), writable=[subtree] if subtree else [])
                launched = ([sys.executable, env['DOMAINS_TEST_BUDGET'], '--name', argv[-1],
                             '--test-scope', '--wall', str(test_limits['wall_seconds']),
                             '--memory', str(test_limits['memory_bytes']),
                             '--receipt', str(resource_receipt), '--', *test] if case_budget else test)
                stdout, stderr, code, timed_out = execute(launched, cwd=ROOT, env=child,
                                                        timeout=test_limits['wall_seconds']+2 if case_budget else timeout, graceful=60 if kind == 'mariadb' else 0,
                                                        processes=processes, index=index, rss_path=rss_path, supervised=owns_descendants)
        except BaseException as error:
            interrupted = error
            stdout, stderr = getattr(error, 'captured_output', (stdout, stderr))
            code, timed_out = 130 if isinstance(error, KeyboardInterrupt) else None, False
        seconds = time.monotonic() - started
        cancelled = interrupted is not None or index in processes.cancelled
        if kind == 'mariadb' and shared_mariadb and not cancelled:
            code, stderr, interrupted = shared_mariadb(argv[-1], code, stderr)
        result = {'kind': kind, 'argv': argv, 'worker': worker, 'exit': code, 'timed_out': timed_out,
                  'time_limit': test_limits['wall_seconds'] if case_budget else timeout, 'cancelled': cancelled, 'peak_rss_kib': None, 'command_error': str(interrupted) if interrupted else None,
                  'runtime_unchanged': False, 'runtime_error': 'Integrity verification did not finish.',
                  'dependency_changes': getattr(interrupted, 'changed_paths', []),
                  'dependency_inventory': getattr(interrupted, 'inventory_detail', None),
                  'guard_complete': False, 'skipped': kind == 'mariadb' and code == 77,
                  'seconds': seconds, 'guard_seconds': 0, 'started_seconds': started-started_run,
                  'finished_seconds': time.monotonic()-started_run}
        if kind == 'native' and code == 0 and (env or {}).get('DOMAINS_TEST_FIXTURE_COSTS') == '1' and argv[-1].endswith('.php'):
            record = re.search(rb'^DOMAINS_FIXTURE_COSTS (.+)$', stderr, re.MULTILINE)
            if record:
                result['fixture_costs'] = json.loads(record[1])
        if phased:
            result['cases'] = test_workers.phase_results(stdout)
            if not result['cases'] or any(row.get('exit') != 0 or not row.get('resources') for row in result['cases']):
                result['exit'] = code = code or 1
        if case_budget:
            result['limits'] = test_limits
            try:
                result['resources'] = json.loads(resource_receipt.read_text())
                if result['resources'].get('wall_seconds', 0) > test_limits['wall_seconds']:  # Stopped before the outer timeout.
                    result.update(timed_out=True, time_limit=test_limits['wall_seconds'])
                if owns_descendants and not syntax_lint and 'peak_rss_bytes' in result['resources']:
                    result['peak_rss_kib'] = result['resources']['peak_rss_bytes']//1024
            except (OSError, ValueError) as error:
                result['exit'] = code = code or 1
                result['resource_error'] = 'Invalid per-test resource receipt: '+type(error).__name__
        value = stdout, stderr, result
        # Execution evidence must survive interruption in the integrity guard,
        # RSS read or failure handling, before the main thread can record it.
        captured[index] = value
        if code and not cancelled and not result['skipped']:
            stop(index)
        if rss_path is not None:
            try:
                result['peak_rss_kib'] = int(rss_path.read_text().splitlines()[-1])
            except (OSError, ValueError, IndexError):
                pass
        if interrupted is not None:
            raise interrupted
        return value

    def record(index, value):
        stdout, stderr, result = value
        captured[index] = value
        completed[index] = result
        try:
            (output/f'{index:03d}.stdout.txt').write_bytes(stdout)
            (output/f'{index:03d}.stderr.txt').write_bytes(stderr)
        except OSError as error:
            result['output_error'] = type(error).__name__
            raise
        outputs_saved.add(index)
        captured.pop(index, None)
        print(json.dumps({'timing': 'command', 'index': index, **{key: result[key] for key in
                         ['kind', 'argv', 'exit', 'timed_out', 'seconds', 'guard_seconds',
                          'started_seconds', 'finished_seconds']}}), flush=True)
        if result['timed_out']:
            print(f"{result['argv'][-1]} went over its {result['time_limit']} second limit.", file=sys.stderr, flush=True)
        if result['kind'] != 'lint' or result['exit']:
            print(stdout.decode(errors='replace').strip(), flush=True)
        if stderr:
            print(stderr.decode(errors='replace').strip(), file=sys.stderr, flush=True)

    runner_error, runner_error_detail = None, None
    try:
        with timing('commands', timings), mariadb_server.shared(env or {}, output) as shared_mariadb:
            if jobs == 1:
                for index in range(len(commands)):
                    record(index, command(index, 0))
                    if stopped.is_set():
                        break
            else:
                with ThreadPoolExecutor(max_workers=jobs) as pool, cancel_on_error(processes):
                    test_scheduling.parallel(pool, commands, env or {}, jobs, stopped, scheduling,
                                             command, record, submitted, wait_for=wait, retry=retry)
    except BaseException as error:
        runner_error = type(error).__name__
        runner_error_detail = str(error)
        processes.cancel()
        # Finalize output and metadata together after the pool has drained.
        for future, index in submitted.items():
            if index not in captured and index not in outputs_saved:
                try:
                    captured[index] = future.result()
                except BaseException:
                    pass
        for index, value in list(captured.items()):
            if index not in outputs_saved:
                try:
                    record(index, value)
                except BaseException:
                    pass
        for index, (kind, argv, started, worker) in attempted.items():
            if index not in completed:
                completed[index] = {'kind': kind, 'argv': argv, 'worker': worker, 'exit': None, 'guard_complete': False,
                                    'timed_out': False, 'cancelled': True, 'peak_rss_kib': None,
                                    'runtime_unchanged': False, 'runtime_error': runner_error,
                                    'skipped': False, 'seconds': time.monotonic()-started,
                                    'guard_seconds': 0, 'started_seconds': started-started_run,
                                    'finished_seconds': time.monotonic()-started_run}
    results = [completed[index] for index in sorted(completed)]
    final_guard_complete, final_guard_error = False, None
    dependency_unchanged, dependency_error, dependency_detail = False, None, None
    try:
        with timing('final_guards', timings):
            for worker in range(jobs):
                rows = [row for row in results if row['worker'] == worker]
                if rows:
                    test_workers.record_source_check(rows, runtime_matches(before, fingerprint), worker=worker)
            try:
                dependency_unchanged = dependency is None or native.verify(dependency[0])[1] == dependency[1]
                for check in worker_checks:
                    check()
            except (ValueError, RuntimeError, OSError, KeyError, TypeError, subprocess.CalledProcessError) as error:
                dependency_unchanged = False
                dependency_error, dependency_detail = type(error).__name__, str(error)
            test_workers.record_source_check(results, runtime_matches(before, fingerprint))
            final_guard_complete = True
    except BaseException as error:
        final_guard_error = type(error).__name__
        runner_error = runner_error or final_guard_error
        dependency_unchanged, dependency_error = False, final_guard_error
    def finish():
        complete = runner_error is None and len(results) == len(commands) and all(r['exit'] == 0 and r['runtime_unchanged'] for r in results) and dependency_unchanged
        # A process stopped by fail-fast or interruption did not fail on its own. It
        # still fails when its completed integrity check found a runtime change.
        cancelled = sorted(index for index, result in completed.items() if result['cancelled'])
        failed_indexes = sorted(index for index, result in completed.items()
                                if (not result['cancelled'] and ((result['exit'] != 0 and not result['skipped'])
                                                                 or not result['runtime_unchanged']))
                                or (result['cancelled'] and result.get('guard_complete') and not result['runtime_unchanged']))
        tree, tree_error = unchanged_tree(checkout)
        first_failure = failures[0] if failures else next(iter(failed_indexes), None)
        timings['run'] = time.monotonic() - started_run
        planned = {argv[-1] for kind, argv in commands if kind != 'lint'}
        receipt = {'php_suite_image': image, 'php_version': php_version, 'php_packages': php_packages,
                   'runner_error': runner_error, 'runner_error_detail': runner_error_detail, 'final_guard_complete': final_guard_complete,
                   'final_guard_error': final_guard_error, 'timings': timings, 'only_tests': sorted(set(only or [])),
                   'lint_base': lint_base, 'coverage': coverage, 'test_options': test_workers.test_options(), 'docker_daemon': docker_daemon,
                   'git_tree': tree, 'git_tree_error': tree_error, 'ae_stripe': ae_stripe,
                   'fail_fast': fail_fast, 'first_failure': first_failure, 'failures': failed_indexes,
                   'cancelled': cancelled, 'commands_planned': len(commands),
                   'plan': [{'index': index, 'kind': kind, 'argv': argv} for index, (kind, argv) in enumerate(commands)],
                   'not_run': [{'index': index, 'kind': kind, 'argv': argv} for index, (kind, argv) in enumerate(commands) if index not in completed],
                   'requested_jobs': requested_jobs or jobs, 'memory_mib': memory_mib,
                   'jobs_explicit': jobs_explicit,
                   'jobs_reduction': ({'requested': requested_jobs, 'actual': jobs,
                                       'reason': 'mariadb' if 'mariadb' in selected else 'memory'}
                                      if requested_jobs and jobs < requested_jobs
                                      and ('mariadb' in selected or not jobs_explicit) else None),
                   'categories': {kind: {'commands_run': len(rows),
                                         'wall_seconds': max(row['finished_seconds'] for row in rows)-min(row['started_seconds'] for row in rows),
                                         'child_seconds': sum(row['seconds'] for row in rows),
                                         'peak_child_rss_kib': max((row['peak_rss_kib'] for row in rows
                                                                    if row['peak_rss_kib'] is not None), default=None)}
                                  for kind in selected if (rows := [row for row in results if row['kind'] == kind])},
                   'omitted_tests': [path for paths in suites.values() for path in paths if path not in planned],
                   'complete': complete, 'jobs': jobs, 'results': results, 'runtime_sha256': before,
                   'selected_suites': selected, 'omitted_suites': [s for s in CATEGORIES if s not in selected],
                   'unimplemented_suites': [s for s, paths in suites.items() if not paths],
                   'dependency': {'commit': native.COMMIT, 'lock_sha256': native.LOCK_SHA256, 'source_sha256': dependency[1]} if dependency else None,
                   'skipped_suites': [r['kind'] for r in results if r['skipped']], 'dependency_unchanged': dependency_unchanged, 'dependency_error': dependency_error, 'dependency_detail': dependency_detail, 'real_provider_calls': 0,
                   'scope': 'Synthetic offline tests and native ZIP install/retention; no live provider, delivered mail, shared-database or production acceptance.'}
        (output/'receipt.json').write_text(json.dumps(receipt, indent=2)+'\n')
        print(json.dumps({'complete': complete, 'commands_run': len(results), 'commands_planned': len(commands),
                          'first_failure': first_failure, 'failures': failed_indexes, 'cancelled': cancelled,
                          'not_run': len(commands)-len(results), 'git_tree': tree,
                          'only_tests': sorted(set(only or [])), 'receipt': str(output/'receipt.json')}))
        if (runner_error is None and len(results) == len(commands) and any(r['skipped'] for r in results) and dependency_unchanged
                and all(r['exit'] in [0, 77] and r['runtime_unchanged'] for r in results)):
            return 77
        return 130 if runner_error == 'KeyboardInterrupt' else 0 if complete else 1

    try:
        return finish()
    except KeyboardInterrupt:
        # The CLI handler masks repeated signals before raising. Rebuild and
        # rewrite a receipt if the first signal interrupted its construction,
        # persistence or console summary, without rerunning any command.
        runner_error = 'KeyboardInterrupt'
        return finish()

def runtime_fingerprint():
    root = ROOT/'Domains'
    def facts(stat):
        return (stat.st_ino, stat.st_mode, stat.st_size, stat.st_mtime_ns, stat.st_ctime_ns)
    result = {'.': facts(root.lstat())}
    pending = [(root, '')]
    while pending:
        directory, prefix = pending.pop()
        with os.scandir(directory) as entries:
            for entry in entries:
                name = prefix + entry.name
                result[name] = facts(entry.stat(follow_symlinks=False))
                if entry.is_dir(follow_symlinks=False):
                    pending.append((entry.path, name+'/'))
    return result

def runtime_matches(before, fingerprint=None):
    try:
        return hashes() == before and (fingerprint is None or runtime_fingerprint() == fingerprint), None
    except (ValueError, OSError) as error:
        return False, type(error).__name__

def positive_integer(value):
    number = int(value)
    if number < 1:
        raise argparse.ArgumentTypeError('Must be positive.')
    return number

def default_suites():
    return [s for s in CATEGORIES if s != 'mariadb' and (s not in FIXTURE_SUITES or os.environ.get('PAYMENTER_TEST_APP'))]

def lint_files(base=None):
    if base is None:
        return [str(p.relative_to(ROOT)) for area in ['Domains', 'tests']
                for p in sorted((ROOT/area).rglob('*.php'))]
    # Resolve the ref first so a leading dash cannot become a diff option.
    revision = subprocess.check_output(['git', 'rev-parse', '--verify', '--end-of-options', base+'^{commit}'],
                                       cwd=ROOT, env=php_suite.host_environment()).decode().strip()
    changed = subprocess.check_output(['git', 'diff', '--name-only', '-z', '--diff-filter=ACMRTUXB',
                                      revision, '--', 'Domains', 'tests'], cwd=ROOT, env=php_suite.host_environment())
    untracked = subprocess.check_output(['git', 'ls-files', '--others', '--exclude-standard', '-z',
                                        '--', 'Domains', 'tests'], cwd=ROOT, env=php_suite.host_environment())
    return sorted({os.fsdecode(p) for p in (changed+untracked).split(b'\0') if p
                   and os.fsdecode(p).endswith('.php') and (ROOT/os.fsdecode(p)).is_file()})

def main(*, launch=False):
    if (ROOT/native.APP).exists():
        os.environ.setdefault('PAYMENTER_TEST_APP', str(ROOT/native.APP))
    timing_option = argparse.ArgumentParser(add_help=False)
    timing_option.add_argument('--timings-from', metavar='RECEIPT', help='Run previous failures first, then longer commands first, within each category.')
    parser = argparse.ArgumentParser(description=__doc__, parents=[timing_option], allow_abbrev=False)
    selection = parser.add_mutually_exclusive_group()
    selection.add_argument('--all', action='store_true', help='Run MariaDB and then all pinned PHP suites, with separate receipts.')
    selection.add_argument('--suite', choices=CATEGORIES, action='append')
    selection.add_argument('--only', nargs='+', action='extend', metavar='TEST_PATH',
                           help='Run only exact registered test paths; not a full boundary run.')
    parser.add_argument('--lint-base', metavar='REF',
                        help='With --suite lint, lint changed PHP against REF, including uncommitted and untracked files.')
    parser.add_argument('--jobs', type=positive_integer)
    parser.add_argument('--memory-mib', type=positive_integer, default=2048,
                        help='Worker memory reservation budget; one GiB per parallel worker.')
    parser.add_argument('--fail-fast', action='store_true', help='Kill in-flight process trees on the first failure.')
    args = parser.parse_args()
    if args.lint_base is not None and args.suite != ['lint']:
        parser.error('--lint-base requires --suite lint alone.')
    if args.all:
        if not os.environ.get('PAYMENTER_TEST_APP'):
            parser.error('All suites require Paymenter: '+php_suite.RELEASE_FIX+'.')
        # The database harness owns Docker. Only the second run enters the delegated, offline PHP scope.
        command = [sys.executable, __file__, *(arg for arg in sys.argv[1:] if arg != '--all')]
        database = subprocess.Popen([*command, '--suite', 'mariadb'])
        try:
            code = database.wait()
        except KeyboardInterrupt:
            # Its own shutdown removes the database container, so give it time before the kill.
            database.terminate()
            with contextlib.suppress(subprocess.TimeoutExpired):
                database.wait(timeout=60)
            database.kill()
            raise
        if code:
            return code
        os.environ.pop('DOMAINS_MARIADB_READ_COMMITTED', None)
        os.execv(sys.executable, command)
    os.umask(0o077)
    checkout = git_tree()
    selected = args.suite or []
    # Every receipt records the requested plan's coverage. A default run without the native fixture is smaller.
    coverage = 'only' if args.only else 'suites' if args.suite else 'full' if FIXTURE_SUITES <= set(default_suites()) else 'fixture-free'
    timings = {}

    def setup_output():
        return Path(os.environ['PHP_SUITE_OUTPUT']) if 'PHP_SUITE_OUTPUT' in os.environ else Path(tempfile.mkdtemp(prefix='domains-tests-'))

    def setup_failure(output, error):
        receipt = output/'receipt.json'
        if not receipt.exists():
            # Setup can change the checkout too, so recheck it as a completed run does.
            tree, tree_error = unchanged_tree(checkout)
            receipt.write_text(json.dumps({'complete': False, 'phase': 'setup', 'error_type': type(error).__name__, 'selected_suites': selected,
                                           'git_tree': tree, 'git_tree_error': tree_error,
                                           'only_tests': args.only or [], 'lint_base': args.lint_base, 'coverage': coverage, 'timings': timings})+'\n')
            print('Setup failed; receipt: '+str(receipt), file=sys.stderr)

    try:
        suites = manifest()
        requested = set(args.only or [])
        unknown = requested - {path for paths in suites.values() for path in paths}
        if unknown:
            raise ValueError('Unregistered test path: '+', '.join(sorted(unknown)))
        selected = ([kind for kind, paths in suites.items() if requested.intersection(paths)] if args.only
                    else list(dict.fromkeys(args.suite or default_suites())))
        if 'mariadb' in selected and len(selected) > 1:
            raise ValueError('Run MariaDB separately from the pinned PHP suites.')
        test_workers.caller_settings(selected, args.only or [])
        omitted, ae_stripe = set(), None
        if FIXTURE_SUITES.intersection(selected) or 'mariadb' in selected:
            omitted, ae_stripe = test_workers.pinned_inputs(ROOT, suites, selected, requested)
        if omitted and coverage == 'full':
            coverage = 'standalone'
    except BaseException as error:
        setup_failure(setup_output(), error)
        raise
    if launch and selected != ['mariadb'] and not php_suite.RUNTIME.is_dir():
        _, arguments = timing_option.parse_known_args()
        return php_suite.domains(ROOT, arguments, coverage=coverage, history=args.timings_from)
    jobs_explicit = args.jobs is not None or 'DOMAINS_TEST_JOBS' in os.environ
    if args.jobs is None:
        try:
            args.jobs = positive_integer(os.environ['DOMAINS_TEST_JOBS']) if 'DOMAINS_TEST_JOBS' in os.environ else max(1, min(4, (os.cpu_count() or 1)//2))
        except (ValueError, argparse.ArgumentTypeError) as error:
            parser.error(str(error))
    output = setup_output()
    runtime = fixture = None
    workers = docker_daemon = None
    resources = contextlib.ExitStack()
    try:
        previous = history(args.timings_from)
        Path(f'/proc/{os.getpid()}/task/{os.getpid()}/children').read_text()
        for name in selected:
            if name != 'lint' and not suites[name]:
                if args.suite:
                    raise ValueError('Suite not implemented: '+name)
                print('Not implemented: '+name, flush=True)
        dependency = None
        php_files = lint_files(args.lint_base) if 'lint' in selected else []
        needs_fixture = bool(FIXTURE_SUITES.intersection(selected))
        if needs_fixture:
            source = os.environ['PAYMENTER_TEST_APP']
            fixture = output/'paymenter'
            with timing("native_fixture", timings):
                # Read-only mounted inputs can be shared even across workers.
                mounted = Path(source).is_dir() and bool(os.statvfs(source).f_flag & os.ST_RDONLY)
                shared = mounted or (args.jobs == 1 and bool(requested)
                                     and requested <= set(suites['native']) | set(suites['ui']))
                snapshot = test_workers.prepare_fixture(source, fixture, output, shared=shared, reuse=bool(args.only))
            dependency = (source, snapshot)
        binary = extension = None
        if selected != ['mariadb']:
            with timing('php_runtime', timings):
                runtime, binary, extension = prepare(native=needs_fixture)
        env = {'PATH': os.environ.get('PATH', '/usr/bin:/bin'), 'LANG': 'C.UTF-8', 'LC_ALL': 'C.UTF-8',
               'PHPRC': '', 'PHP_INI_SCAN_DIR': '', 'TMPDIR': str(output), 'PYTHONDONTWRITEBYTECODE': '1'}
        env.update({name: os.environ[name] for name in test_workers.RUNNER_ENV if name in os.environ})
        if 'ui' in selected:
            env.update({name: os.environ[name] for name in BROWSER_ENV if name in os.environ})
        if binary:
            env.update(PAYMENTER_TEST_PHP=str(binary), PAYMENTER_TEST_CURL_EXTENSION=str(extension))
        if 'mariadb' in selected:
            mariadb, docker_daemon = test_workers.mariadb_environment(os.environ, resources)
            env.update(mariadb, DOMAINS_MARIADB_READ_COMMITTED=os.environ.get('DOMAINS_MARIADB_READ_COMMITTED','0'))
        if fixture:
            env.update(PAYMENTER_TEST_FIXTURE=str(fixture), PAYMENTER_TEST_NATIVE_EXTENSIONS=str(extension.parent),
                       LD_LIBRARY_PATH=str(runtime/'usr/lib/x86_64-linux-gnu'))
            if not args.only or len(requested.intersection(suites['native'])) >= test_workers.SNAPSHOT_FILES:
                with timing('databases', timings):
                    test_workers.prepare_databases(env, output, ROOT)
            with timing('opcodes', timings):
                test_workers.prepare_opcodes(env, output, ROOT, whole=not args.only)
        php = str(ROOT/'scripts/php-test')
        batch = 32 if env.get('DOMAINS_TEST_CGROUP') else 1
        commands = [('lint', [php, '-l', *php_files[index:index+batch]])
                    for index in range(0, len(php_files), batch)]
        if test_files := [path for path in php_files if path.startswith('tests/')]:
            commands.append(('lint', [php, 'tests/unused-imports.php', *test_files]))
        if 'lint' in selected and 'runner' not in selected:  # The runner suite includes this scan.
            commands.append(('lint', [php, 'tests/php83-compatibility-test.php']))
        for kind, paths in suites.items():
            if kind in selected:
                for path in paths:
                    if (requested and path not in requested) or path in omitted:
                        continue
                    argv = [sys.executable] if path.endswith('.py') else [php]
                    if kind == 'native' and path.endswith('.php') and env.get('DOMAINS_TEST_FIXTURE_COSTS') == '1':
                        argv += ['-d', 'domains_fixture_costs=1']
                    commands.append((kind, [*argv, path]))
        if not commands:
            raise ValueError('No runnable suites selected.')
        commands = order_commands(commands, previous)
        (output/'plan.json').write_text(json.dumps([{'index': i, 'kind': kind, 'argv': argv} for i, (kind, argv) in enumerate(commands)]))
        if not env.get('DOMAINS_TEST_CGROUP') and args.memory_mib < 2048 and any(kind == 'ui' or Path(argv[-1]).name.startswith('test_installed_') for kind, argv in commands if kind != 'lint'):
            raise ValueError('Installed-package and UI checks require a memory budget of at least 2048 MiB.')
        jobs = 1 if 'mariadb' in selected else bounded_jobs(args.jobs, args.memory_mib, explicit=jobs_explicit)
        worker_check = None
        if jobs > 1:
            with timing('worker_environments', timings):
                workers, runtime_snapshot = test_workers.environments(env, output, jobs, runtime)
            worker_check = lambda: test_workers.verify(workers, runtime_snapshot)
        return run(commands, env, output, selected, suites, dependency, jobs=jobs, workers=workers, worker_check=worker_check,
                   timings=timings, only=args.only, fail_fast=args.fail_fast, requested_jobs=args.jobs, memory_mib=args.memory_mib,
                   jobs_explicit=jobs_explicit, lint_base=args.lint_base, checkout=checkout, coverage=coverage, ae_stripe=ae_stripe,
                   retry=test_scheduling.known_failures(commands, previous), docker_daemon=docker_daemon)
    except BaseException as error:
        setup_failure(output, error)
        raise
    finally:
        resources.close()
        shutil.rmtree(output/'workers', ignore_errors=True)
        if fixture:
            shutil.rmtree(fixture, ignore_errors=True)

def interrupted(signum, frame):
    # Once shutdown begins, another signal must not interrupt tree draining or
    # receipt finalization. The finite scheduler wait dispatches the first one.
    signal.signal(signal.SIGTERM, signal.SIG_IGN)
    signal.signal(signal.SIGINT, signal.SIG_IGN)
    raise KeyboardInterrupt

if __name__ == '__main__':
    signal.signal(signal.SIGTERM, interrupted)
    signal.signal(signal.SIGINT, interrupted)
    raise SystemExit(main(launch=True))
