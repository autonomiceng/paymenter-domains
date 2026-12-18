# MIT, Copyright (c) 2026 Autonomic Engineering.
"""Exercise the native lifecycle of the current ZIP."""
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import time
import zipfile
import stat
import sqlite3
from contextlib import closing
import uuid

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT/'scripts'))
import build
import installed_fixture

def refuse_unsafe_archives(root, current):
    # Refuse before native upload, which executes extension PHP and has no
    # knowledge of our release manifest. These checks never consume an upload.
    for name, reason in [(build.MANIFEST, 'Embedded manifest'), ('Domains/Mail/DomainNotice.php', 'Embedded manifest'), ('Domains/scripts/conversion/Converter.php', 'Development or private')]:
        bad = root/'refused.zip'
        with zipfile.ZipFile(root/'current'/current['archive']) as original, zipfile.ZipFile(bad, 'w') as changed:
            for entry in original.infolist():
                payload = original.read(entry)
                if entry.filename == name:
                    payload = b'{}' if name == build.MANIFEST else payload+b'\n// altered fixture\n'
                changed.writestr(entry, payload)
            if name == 'Domains/scripts/conversion/Converter.php':
                entry = zipfile.ZipInfo(name); entry.external_attr = (stat.S_IFREG | 0o644) << 16
                changed.writestr(entry, b'<?php')
        try:
            build.verify(bad)
        except ValueError as error:
            if reason not in str(error):
                raise AssertionError('Archive refused for the wrong reason') from error
        else:
            raise AssertionError('Unsafe archive reached native upload boundary')


def upgrade(phase, root, database, env, receipts, installed):
    """A retained install with paid and uncertain work upgrades across one added schema step; the same package installs fresh."""
    phase('seed')
    before = root/'before-upgrade.sqlite'
    with closing(sqlite3.connect(database)) as source, closing(sqlite3.connect(before)) as target:
        source.backup(target)
    receipts['next'] = installed_fixture.package(installed_fixture.schema_step_source(root/'next-source'), root/'next')
    env['PACKAGE_MIGRATIONS'] = str(int(env['PACKAGE_MIGRATIONS']) + 1)
    phase('upgrade-stopped', 'next')
    phase('upgrade-restart')
    # The recovery the refusal names: restore the backup taken before the upgrade, then upload again.
    with closing(sqlite3.connect(before)) as source, closing(sqlite3.connect(database)) as target:
        source.backup(target)
    phase('upload', 'next')
    phase('upgrade-reopened')
    phase('verify')
    shutil.rmtree(installed)
    fresh = root/'upgrade-fresh.sqlite'; fresh.touch()
    env['PACKAGE_DATABASE'] = str(fresh)
    phase('install', 'next')


def main(scenario, *, private_copy=False):
    if scenario not in ('held', 'fresh', 'enom-live', 'acquisition', 'enom-exchange', 'enom-test-registration', 'enom-test-renewal', 'enom-test-management', 'enom-test-transfer', 'namesilo-renewal', 'namesilo-enrollment', 'upgrade'):
        raise ValueError('Unknown installed package scenario')
    began = time.monotonic()
    # Keep scenario limits above the measured identity and management costs.
    scenario_timeout = (
        110
        if scenario == "held"
        else 90 if scenario == "enom-test-management" else None
    )
    scenario_deadline = (
        began + scenario_timeout if scenario_timeout is not None else None
    )
    fixture = Path(os.environ["PAYMENTER_TEST_FIXTURE"])
    if not (fixture / ".domains-fixture.json").is_file():
        raise ValueError("Runner-created pristine copy required")
    # A real native ZIP install and fresh PHP boots are essential here; a stub
    # cannot prove upload discovery, migrations, retained data or installed paths.
    # Composer inputs/builds are shared; each scenario still owns its DB and app.
    with installed_fixture.lifecycle(fixture, scenario, private_copy=private_copy) as (root, app):
        setup_started = time.monotonic()
        installed = app / "extensions/Servers/Domains"
        if installed.is_symlink():
            installed.unlink()
        elif installed.exists():
            shutil.rmtree(installed)
        for path in (app / "bootstrap/cache").glob("*.php"):
            path.unlink()
        current = installed_fixture.package(ROOT / "Domains", root / "current")
        receipts = {'current': current}
        print(
            json.dumps(
                {
                    "timing": "fixture_setup",
                    "scenario": scenario,
                    "seconds": round(time.monotonic() - setup_started, 3),
                }
            ),
            flush=True,
        )
        evidence = {
            "installed_package": True,
            "scenario": scenario,
            "zip_sha256": current["archive_sha256"],
            "real_provider_calls": 0,
        }
        if scenario == "held":
            refuse_unsafe_archives(root, current)
            evidence['unsafe_archives_refused'] = 3
        # Every scenario owns its app copy and retained database.
        database = root/(scenario+'.sqlite'); database.touch()
        retained = root/(scenario+'-retained.json')
        migrations = root/(scenario+'-migrations.json')
        migration_count = len(list((ROOT/'Domains/database/migrations').glob('*.php')))
        env = dict(os.environ, PAYMENTER_TEST_FIXTURE=str(app), PACKAGE_DATABASE=str(database),
                   PACKAGE_RETAINED=str(retained), PACKAGE_MIGRATION_RECEIPT=str(migrations), PACKAGE_MIGRATIONS=str(migration_count))
        def phase(name, package=None, worker=None):
            phase_started = time.monotonic()
            package_seconds = 0.0
            print(json.dumps({'timing': 'phase_start', 'scenario': scenario, 'phase': name}), flush=True)
            run_env = dict(env, PACKAGE_PHASE=name)
            run_env['PACKAGE_TIMINGS'] = '1'
            if worker is not None:
                run_env['PACKAGE_RACE_WORKER'] = str(worker)
            if package:
                package_started = time.monotonic()
                run_env['PACKAGE_ZIP'] = str(installed_fixture.upload(root, package, receipts[package]))
                package_seconds = time.monotonic() - package_started
            phase_limit = 120 if name == 'enom-live' else 45
            timeout = phase_limit
            try:
                if scenario_deadline is not None:
                    remaining = scenario_deadline - time.monotonic()
                    if remaining <= 0:
                        raise TimeoutError(f'Installed package {scenario} phase {name} exhausted the {scenario_timeout}-second scenario deadline')
                    timeout = min(phase_limit, remaining)
                argv = [str(ROOT/'scripts/php-test'), str(ROOT/'tests/package-lifecycle.php')]
                if os.environ.get('DOMAINS_TEST_CGROUP'):
                    resource = Path(os.environ['DOMAINS_TEST_RECEIPTS'])/('installed-'+uuid.uuid4().hex+'.json')
                    # Keep the admitted phase's 30-second bound; focused phases reduce its work.
                    # Leave receipt/descendant cleanup time outside that bound, while the
                    # original scenario deadline still caps the complete lifecycle.
                    case_wall = min(60 if phase_limit == 120 else 30, timeout)
                    receipt_timeout = case_wall+2
                    if scenario_deadline is not None:
                        receipt_timeout = min(case_wall+2, scenario_deadline-time.monotonic())
                    status = subprocess.run([sys.executable, os.environ['DOMAINS_TEST_BUDGET'], '--name', scenario+'/'+name,
                                             '--test-scope', '--wall', str(case_wall), '--memory', str(256*1024**2),
                                             '--receipt', str(resource), '--', *argv], cwd=ROOT, env=run_env, timeout=receipt_timeout).returncode
                    measured = json.loads(resource.read_text()) if resource.exists() else None
                    print(json.dumps(dict(timing='installed_case', label=scenario+'/'+name,
                                          argv=[*argv, scenario, name, str(worker)], exit=status,
                                          seconds=time.monotonic()-phase_started, resources=measured)), flush=True)
                    if status or measured is None:
                        raise subprocess.CalledProcessError(status or 1, argv)
                else:
                    subprocess.run(argv, cwd=ROOT, env=run_env, check=True, timeout=timeout)
            except subprocess.TimeoutExpired as error:
                if scenario_deadline is not None and time.monotonic() >= scenario_deadline:
                    raise TimeoutError(f'Installed package {scenario} phase {name} exhausted the {scenario_timeout}-second scenario deadline') from error
                raise TimeoutError(f'Installed package {scenario} phase {name} exceeded {timeout} seconds') from error
            finally:
                print(json.dumps({'timing': 'phase_finish', 'scenario': scenario, 'phase': name,
                                  'seconds': round(time.monotonic() - phase_started, 3),
                                  'package_seconds': round(package_seconds, 3)}), flush=True)
        phase('install', 'current')
        if scenario in ('acquisition', 'enom-exchange'):
            # Seed once through the real ZIP uploader, then fork committed SQLite bytes.
            with closing(sqlite3.connect(database)) as source, closing(sqlite3.connect(root/'installed-seed.sqlite')) as target:
                source.backup(target)
        def isolated_phase(name):
            with closing(sqlite3.connect(root/'installed-seed.sqlite')) as source, closing(sqlite3.connect(database)) as target:
                source.backup(target)
            phase(name)
        if scenario == 'held':
            phase('held')
            # Staff identity, balance and rotation run from source in tests/enom-identity-*-test.php.
            phase('catalogue')
            phase('upload', 'current')
            phase('catalogue-retained')
            evidence['test_catalogue_fresh_reinstall'] = True
            evidence['fresh_installed_registration_held'] = True
        elif scenario == 'enom-live':
            phase('enom-live')
            evidence['live_registration_renewal_and_refusals_offline'] = True
        elif scenario == 'enom-test-transfer':
            for group in ('arrival', 'capacity', 'preflight', 'contacts'):
                phase('enom-test-transfer-group-'+group)
            phase('enom-test-transfer-restart')
            evidence['test_transfer_paid_code_cap_history_restart_timeout'] = True
        elif scenario == 'enom-test-management':
            phase('enom-test-management')
            phase('enom-test-management-restart')
            evidence['test_management_readback_and_restart'] = True
        elif scenario == 'enom-test-renewal':
            phase('enom-test-renewal-group-seed')
            with closing(sqlite3.connect(database)) as source, closing(sqlite3.connect(root/'installed-seed.sqlite')) as target:
                source.backup(target)
            for group in ('policy', 'confirmation', 'refusals', 'history', 'replacement', 'cap'):
                isolated_phase('enom-test-renewal-group-'+group)
            phase('enom-test-renewal-group-race')
            phase('enom-test-renewal-restart')
            from concurrent.futures import ThreadPoolExecutor
            for race in ('issue', 'admit'):
                with ThreadPoolExecutor(max_workers=2) as workers:
                    list(workers.map(lambda worker: phase('enom-test-renewal-race-'+race, worker=worker), (1, 2)))
            phase('enom-test-renewal-race-verify')
            evidence['overlapping_issuance_and_admission_workers'] = True
            evidence['test_renewal_native_payment_charge_expiry'] = True
        elif scenario == 'enom-test-registration':
            for group in ('contracts', 'work', 'contacts', 'cap', 'balance', 'reconciliation', 'scope', 'checkout'):
                phase('enom-test-registration-group-'+group)
            phase('enom-test-cap-seed')
            phase('enom-test-cap-refuse')
            shutil.rmtree(installed)
            phase('reinstall', 'current')
            phase('enom-test-cap-refuse-reinstall')
            evidence['test_registration_and_shared_cap'] = True
        elif scenario == 'enom-exchange':
            phase('exchange-contracts')
            for group in ('dispatch', 'authority', 'reconciliation'):
                isolated_phase('enom-exchange-group-'+group)
            evidence['bounded_enom_exchange'] = True
        elif scenario == 'namesilo-enrollment':
            phase(scenario)
            evidence['namesilo_ote_enrollment'] = True
        elif scenario.startswith('namesilo-'):
            phase(scenario)
            evidence['namesilo_frozen_nexus' if scenario.endswith('registration') else 'namesilo_renewal_readback'] = True
        elif scenario == 'upgrade':
            upgrade(phase, root, database, env, receipts, installed)
            evidence.update(retained_schema_step=True, stopped_step_not_recorded=True, unknown_and_out_of_order_history_refused=True,
                            restart_after_stopped_step_refused=True, schema_step_fresh_install=True)
        elif scenario == 'acquisition':
            for group in ('guards', 'dispatch'):
                isolated_phase('acquisition-group-'+group)
            evidence['typed_acquisition_routing'] = True
        else:
            phase('seed')
            phase('upload', 'current')
            phase('verify')
            evidence.update(activation_default_off=True)
            phase('template-defaults')
            phase('upload', 'current')
            # Repeat the native upgrade after the old template defaults have been updated.
            phase('verify-repeat-upgrade')
            phase('server-delete')
            # A cold boot after the uninstall hook, before reinstall restores any file it removed.
            phase('verify')
            # Model removal of runtime files / database restoration in this private copy.
            shutil.rmtree(installed)
            phase('reinstall', 'current')
            phase('verify-reinstall')
            evidence.update(same_zip_reinstall=True, native_delete_refused=True,
                            retained_install_branch=True, uninstall_hook_retained=True,
                            retained_contact_and_partial_return_replay=True)
            evidence['fresh_install'] = True
        print(json.dumps(evidence))
        print(json.dumps({'timing': 'scenario', 'scenario': scenario,
                          'seconds': round(time.monotonic() - began, 3)}), flush=True)


if __name__ == '__main__':
    main('held')
