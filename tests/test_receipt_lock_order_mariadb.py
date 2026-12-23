#!/usr/bin/env python3
"""Terminal and payable native receipts beside another customer's decision and the same customer's checkout.
The terminal receipt takes no Domains locks; the pending receipt takes only the invoice status lock.
A customer who turns Auto-renew off beside a partial payment waits for it, and it stays on the open invoice."""
# MIT, Copyright (c) 2026 Autonomic Engineering.
import json
from pathlib import Path
import subprocess
import sys
from test_schema_mariadb import PREFIXED, ROOT, run, worker_logs


def proof(text):
    return json.loads(next(line for line in reversed(text.splitlines()) if line.startswith('{')))


def exercise(command, php_args, env, scratch):
    barriers = scratch
    logs = worker_logs(scratch)
    env = dict(env, RECEIPT_BARRIERS=str(barriers))
    script = str(ROOT/'tests/Support/mariadb-receipt-lock-order.php')
    command('receipt-seed', php_args+[script], env=dict(env, RECEIPT_PHASE='seed'), timeout=180)
    proofs = []
    for case in ('gate-checkout', 'other', 'checkout', 'closure', 'off'):
        cell = dict(env, RECEIPT_CASE=case, RECEIPT_NAME=case)
        with (logs/(case+'.stdout')).open('xb') as stdout, (logs/(case+'.stderr')).open('xb') as stderr:
            receipt = subprocess.Popen(php_args+[script], cwd=ROOT, env=dict(cell, RECEIPT_PHASE='receipt'), stdout=stdout, stderr=stderr)
            try:
                result = command('receipt-runner-'+case, php_args+[script], env=dict(cell, RECEIPT_PHASE='runner'), timeout=90, check=False)
                receipt_code = receipt.wait(timeout=60)
            finally:
                if receipt.poll() is None:
                    receipt.terminate()
                    try:
                        receipt.wait(timeout=5)
                    except subprocess.TimeoutExpired:
                        receipt.kill(); receipt.wait()
        native = proof((logs/(case+'.stdout')).read_text())
        other = proof(result.stdout.decode())
        if receipt_code != 0 or not native['complete'] or result.returncode != 0 or not other['complete']:
            raise AssertionError('Unexpected receipt outcome for '+case+': '+str((native, other))+'; inspect '+str(logs))
        proofs.append(dict(native, other=other))
    return {'complete': True, 'prefix': env['SCHEMA_PREFIX'], 'cases': proofs, 'real_provider_calls': 0}


if __name__ == '__main__':
    try:
        result = run(exercise=exercise, prefixes=PREFIXED)
        raise SystemExit(77 if result.get('skipped') else (0 if result['complete'] else 1))
    except Exception as error:
        print(type(error).__name__+': '+str(error), file=sys.stderr)
        raise SystemExit(1)
