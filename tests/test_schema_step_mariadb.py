#!/usr/bin/env python3
"""Socket-only MariaDB check that a schema step stopped after its committed DDL is not adopted on restart.

MariaDB commits each DDL statement, so a step can leave its column behind without being recorded. The restart stops
and names its recovery; after that recovery the same upgrade runs the step and verifies the result.
"""
# MIT, Copyright (c) 2026 Autonomic Engineering.
import json
import sys
from test_schema_mariadb import ROOT, run

sys.path.insert(0, str(ROOT/'scripts'))
import installed_fixture


def exercise(command, php_args, env, scratch):
    script = str(ROOT/'tests/Support/mariadb-schema-step.php')
    command('schema-step-install', php_args+[script], env=dict(env, SCHEMA_STEP_PHASE='install'), timeout=180)
    after = dict(env, DOMAINS_SCHEMA_PACKAGE=str(installed_fixture.schema_step_source(scratch/'next')))
    command('schema-step-stopped', php_args+[script], env=dict(after, SCHEMA_STEP_PHASE='stopped', DOMAINS_PROBE_STOP='1'), timeout=120)
    result = command('schema-step-restart', php_args+[script], env=dict(after, SCHEMA_STEP_PHASE='restart'), timeout=180)
    proof = json.loads(result.stdout.decode().splitlines()[-1])
    if not proof['complete'] or proof['prefix'] != env['SCHEMA_PREFIX'] or proof.get('committed_step_refused') is not True \
            or proof.get('resumed_after_restore') is not True:
        raise AssertionError('Schema step restart proof incomplete')
    return dict(proof, real_provider_calls=0)


if __name__ == '__main__':
    try:
        result = run(exercise=exercise)
        raise SystemExit(77 if result.get('skipped') else (0 if result['complete'] else 1))
    except Exception as error:
        print(type(error).__name__+': '+str(error), file=sys.stderr)
        raise SystemExit(1)
