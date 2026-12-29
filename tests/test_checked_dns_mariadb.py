#!/usr/bin/env python3
"""Checked changes wait for the current inventory, expiry and reference under the writer locks."""
# MIT. See LICENSE.
import json
import subprocess
import sys
from test_schema_mariadb import PREFIXED, ROOT, run, worker_logs


def exercise(command, php_args, env, scratch):
    logs = worker_logs(scratch)
    script = php_args + [str(ROOT/'tests/Support/mariadb-checked-dns.php')]
    env = dict(env, DNS_BARRIERS=str(scratch))
    command('dns-seed', script, env=dict(env, DNS_PHASE='seed'), timeout=180)
    proofs = []
    for case in ('sibling', 'shared', 'expiry', 'switch', 'duplicate', 'renew', 'competing'):
        cell = dict(env, DNS_CASE=case)
        with (logs/(case+'.stdout')).open('xb') as stdout, (logs/(case+'.stderr')).open('xb') as stderr:
            first = subprocess.Popen(script, cwd=ROOT, env=dict(cell, DNS_PHASE='first'), stdout=stdout, stderr=stderr)
            try:
                result = command('dns-'+case, script, env=dict(cell, DNS_PHASE='second'), timeout=90, check=False)
                if first.wait(timeout=45) != 0 or result.returncode != 0:
                    raise AssertionError('DNS race failed. Inspect private logs in '+str(logs))
            finally:
                if first.poll() is None:
                    first.terminate()
                    try:
                        first.wait(timeout=5)
                    except subprocess.TimeoutExpired:
                        first.kill()
                        first.wait()
        proof = json.loads(result.stdout.decode().splitlines()[-1])
        if not proof['complete'] or proof['case'] != case:
            raise AssertionError('Wrong DNS proof for '+case)
        proofs.append(proof)
    return {'complete': True, 'prefix': env['SCHEMA_PREFIX'], 'cases': proofs, 'real_provider_calls': 0}


if __name__ == '__main__':
    try:
        result = run(exercise=exercise, prefixes=PREFIXED)
        raise SystemExit(77 if result.get('skipped') else (0 if result['complete'] else 1))
    except Exception as error:
        print(type(error).__name__+': '+str(error), file=sys.stderr)
        raise SystemExit(1)
