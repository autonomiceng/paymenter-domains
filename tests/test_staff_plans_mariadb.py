#!/usr/bin/env python3
"""Socket-only MariaDB check that the staff domain list, request list and alert counts read no whole history table.

SQLite plans differently, so a query count there cannot show it. The pages run against 2,048 finished requests, each
with its step, attempt, evidence and resolved alert, and MariaDB counts the rows that every query they make reads.
"""
# MIT, Copyright (c) 2026 Autonomic Engineering.
import json
import sys
from test_schema_mariadb import ROOT, run


def exercise(command, php_args, env, scratch):
    result = command('staff-plans', php_args+[str(ROOT/'tests/Support/mariadb-staff-plans.php')], env=env, timeout=180)
    proof = json.loads(result.stdout.decode().splitlines()[-1])
    if not proof['complete'] or proof['prefix'] != env['SCHEMA_PREFIX'] or not all(proof['most_rows'].values()):
        raise AssertionError('Staff plan proof incomplete')
    return dict(proof, real_provider_calls=0)


if __name__ == '__main__':
    try:
        result = run(exercise=exercise, prefixes=('',))
        raise SystemExit(77 if result.get('skipped') else (0 if result['complete'] else 1))
    except Exception as error:
        print(type(error).__name__+': '+str(error), file=sys.stderr)
        raise SystemExit(1)
