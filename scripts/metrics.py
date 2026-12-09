#!/usr/bin/env python3
# MIT, Copyright (c) 2026 Autonomic Engineering.
"""Measure a Domains source tree without loading PHP or connecting to a database.

Equivalent decisions (including money outcomes and identity drift guards) and
the distinction between historical evidence and copied state require review.
"""

import argparse
from collections import Counter, defaultdict
import json
import os
from pathlib import Path
import re

ROOT = Path(__file__).resolve().parents[1]
NAMESPACE = r'Paymenter\Extensions\Servers\Domains' + '\\'
STRING = r"'(?:\\.|[^'\\])*'" + r'|"(?:\\.|[^"\\])*"'
LEXICAL = re.compile(STRING + r'|/\*.*?\*/|//[^\n]*|#(?!\[)[^\n]*', re.S)
TYPE = re.compile(r'\b(class|enum|interface|trait)\s+(\w+)(?:\s*:\s*\w+)?(?:\s+(?:extends|implements)\s+[^{};]+)?\s*\{')
INDEX = r'(?:primary|unique|index|fullText|spatialIndex)'
COLUMN_LITERAL = r"""(?:'\w+'|"\w+")"""
INDEX_COLUMNS = re.compile(
    rf'\s*({COLUMN_LITERAL}|\[\s*{COLUMN_LITERAL}(?:\s*,\s*{COLUMN_LITERAL})*\s*,?\s*\])\s*(?=[,)])')
IF_BRANCH = re.compile(r'\bif\s*\(')
ELSE_BRANCH = re.compile(r'\s*else(?:(?:if|\s+if)\s*(\()|\s*(\{))')
BLOCK_START = re.compile(r'\s*\{')
AUTO_ID = {'id', 'increments', 'bigIncrements', 'mediumIncrements', 'smallIncrements', 'tinyIncrements'}
PROVIDER = r"""['"](?:enom|namesilo)['"]"""
COMPARE = r'(?:===|!==|==|!=|<=>)'


# These counters are source-level tripwires, not a PHP type or data-flow analysis.
# Keep retired names so dangling references still count after a schema removal.
DOMAINS_TABLES = {
    'domains_accounts', 'domains_dns_templates', 'domains_domains', 'domains_enom_live_calls',
    'domains_events', 'domains_native_intents', 'domains_obligation_alerts', 'domains_observation_work',
    'domains_operation_attempts', 'domains_operation_evidence', 'domains_operation_steps', 'domains_operations',
    'domains_prices', 'domains_public_read_pool', 'domains_read_budgets', 'domains_runtime_turns',
    'domains_sales_policies', 'domains_tlds', 'domains_user_deletions',
}
JSON_FIELDS = ('funding', 'policy', 'cost', 'attempt')
INTERNAL_COUNTERS = (
    'Authority/operation save hooks',
    'Authority/operation writer files',
    'Authority/state writer files',
    'Authority/stale claim reason writer files',
    'Money/credit writer files',
    'Holding/expiry writer files',
    'Ownership/settings writer files',
    'Ownership/external table reader files',
    *(f'JSON keys/{field}' for field in JSON_FIELDS),
)
EXTERNAL_COUNTERS = (
    'Landing/production table reference files',
    'Landing/files naming Domains internals',
    'AE Stripe/dynamic Domains references',
)
RESET_COUNTERS = INTERNAL_COUNTERS + EXTERNAL_COUNTERS
MUTATIONS = r'(?:update|fill|forceFill|create|insert|upsert|updateOrCreate|firstOrCreate)'
ASSIGN = r'\s*(?:(?:\?\?|[+\-*/.])?=)(?!=|>)'
EXTERNAL_TABLE = re.compile(r"""(?:\bDB::table|->(?:join|leftJoin|rightJoin|from))\s*\(\s*['"]ae_stripe_\w+['"]""")
SETTINGS_SOURCE = r"""(?:\bSetting::|\bnew\s+Setting\b|(?:->|::)settings\s*\(|\bDB::table\s*\(\s*['"]settings['"])"""
CREDIT_SOURCE = r"""(?:\bCredit::|\bnew\s+Credit\b|\bDB::table\s*\(\s*['"]credits['"])"""
SOURCE_SUFFIXES = {'.php', '.py', '.js', '.mjs', '.cjs', '.ts', '.sh', '.sql'}


def blank(match):
    return re.sub(r'[^\n]', ' ', match[0])


def code_only(source):
    return LEXICAL.sub(lambda match: match[0] if match[0][0] in "'\"" else blank(match), source)


def without_strings(source):
    return re.sub(STRING, blank, source)


def closing_delimiter(source, start, opening='{', closing='}'):
    depth = 1
    for token in re.finditer(re.escape(opening) + '|' + re.escape(closing), source[start:]):
        depth += 1 if token[0] == opening else -1
        if depth == 0:
            return start + token.start()
    raise ValueError('Unclosed declaration')


def count_indexes(body, declarations):
    """Add sequential declarations and take the highest multiplicity across alternatives."""
    def count_range(start, end):
        counts = Counter()
        cursor = search_from = start
        while branch := IF_BRANCH.search(body, search_from, end):
            condition_end = closing_delimiter(body, branch.end(), '(', ')')
            block = BLOCK_START.match(body, condition_end + 1, end)
            if not block:
                # There is no braced alternative to coalesce.
                search_from = condition_end + 1
                continue

            counts.update(index for offset, index in declarations if cursor <= offset < branch.start())
            block_end = closing_delimiter(body, block.end())
            alternatives = count_range(block.end(), block_end)
            cursor = block_end + 1
            while alternative := ELSE_BRANCH.match(body, cursor, end):
                block_start = alternative.end()
                if alternative[1]:
                    condition_end = closing_delimiter(body, block_start, '(', ')')
                    block = BLOCK_START.match(body, condition_end + 1, end)
                    if not block:
                        break
                    block_start = block.end()
                block_end = closing_delimiter(body, block_start)
                alternatives |= count_range(block_start, block_end)
                cursor = block_end + 1
            counts.update(alternatives)
            search_from = cursor

        counts.update(index for offset, index in declarations if cursor <= offset < end)
        return counts

    return count_range(0, len(body)).total()


def imports(source):
    """Read namespace imports before the first named type, including grouped imports."""
    first_type = TYPE.search(without_strings(source))
    header = source[:first_type.start()] if first_type else source
    for match in re.finditer(r'(?:^|(?<=;))\s*use\s+([^;]+);', header, re.M):
        prefix, group, suffix = match[1].partition('{')
        for item in (suffix.rstrip('}') if group else prefix).split(','):
            parts = item.strip().split()
            if not parts or parts[0] in {'function', 'const'}:
                continue
            target = ((prefix if group else '') + parts[0]).lstrip('\\')
            name = parts[-1] if len(parts) == 3 else target.rsplit('\\', 1)[-1]
            yield name, target


def relative_class(name, scope):
    if name.startswith('\\'):
        return name[1:]
    first, _, rest = name.partition('\\')
    if first in scope:
        return '\\'.join(filter(None, (scope[first], rest)))
    return '\\'.join(filter(None, (scope[''], name)))


def table_constants(source):
    return dict(re.findall(r"""\bconst\s+(\w+)\s*=\s*['"](domains_\w+)['"]""", source))


def schema_metrics(sources, namespaces, scopes, constants):
    registry = 'Domains/Installation/Registry.php'
    registered = re.search(r'\bconst\s+SCHEMAS\s*=\s*\[(.*?)\];', sources.get(registry, ''), re.S)
    if not registered:
        raise ValueError(f'Missing SCHEMAS registry in {registry}')
    tables = {}
    for name in re.findall(r'([\w\\]+)\s*::class', registered[1]):
        qualified = relative_class(name, scopes[registry])
        path = namespaces[qualified]
        source = sources[path]
        keys = constants.get(qualified, {})
        declarations = re.finditer(
            r"""(?:(['"])(domains_\w+)\1|self::(\w+))\s*=>\s*(?:static\s+)?function\s*\("""
            r'\\?Blueprint\s+(\$\w+)\s*\)\s*(?::\s*void\s*)?\{', source)
        count = 0
        masked = without_strings(source)
        for match in declarations:
            count += 1
            table = match[2] or keys[match[3]]
            if table in tables:
                raise ValueError(f'Duplicate schema declaration for {table}')
            body_end = closing_delimiter(masked, match.end())
            body = source[match.end():body_end]
            columns = set()
            indexes = []
            unparsed_indexes, primary = 0, False
            for call in re.finditer(re.escape(match[4]) + r"""->(\w+)\s*\(([^;]*);""", body):
                method, arguments = call.groups()
                if method == 'primary':
                    primary = True
                elif re.fullmatch(INDEX, method):
                    # Index names may differ across drivers; type and ordered columns identify the logical index.
                    indexed = INDEX_COLUMNS.match(arguments)
                    if indexed:
                        index_columns = tuple(literal[1:-1] for literal in re.findall(COLUMN_LITERAL, indexed[1]))
                        indexes.append((call.start(), (method, index_columns)))
                    else:
                        unparsed_indexes += 1
                elif method != 'foreign':
                    name = re.match(r"""\s*['"](\w+)['"]""", arguments)
                    if method in {'timestamps', 'nullableTimestamps', 'timestampsTz'}:
                        columns.update(('created_at', 'updated_at'))
                    elif method in {'morphs', 'nullableMorphs'} and name:
                        morph_columns = (name[1] + '_type', name[1] + '_id')
                        columns.update(morph_columns)
                        indexes.append((call.start(), ('index', morph_columns)))
                    elif name:
                        columns.add(name[1])
                    elif method == 'id':
                        columns.add('id')
                    else:
                        raise ValueError(f'Unsupported column declaration {table}.{method}')
                    modifiers = re.findall(r'->(' + INDEX + r')\s*\(', without_strings(arguments))
                    primary |= method in AUTO_ID or 'primary' in modifiers
                    for modifier in modifiers:
                        if modifier != 'primary':
                            if name or method == 'id':
                                column = name[1] if name else 'id'
                                indexes.append((call.start(), (modifier, (column,))))
                            else:
                                unparsed_indexes += 1
            logical_indexes = count_indexes(masked[match.end():body_end], indexes)
            tables[table] = (len(columns), logical_indexes + unparsed_indexes + primary)
        if not count:
            raise ValueError(f'No Blueprint table definitions in {path}')
    return tables


def array_entries(source, start, end, nested=False):
    """Yield literal keys and their value offsets, optionally inside nested expressions."""
    depth = 0
    for token in re.finditer(STRING + r'|[\[\](){}]', source[start:end]):
        value = token[0]
        if value in '[({':
            depth += 1
        elif value in '])}':
            depth -= 1
        elif nested or depth == 0:
            arrow = re.match(r'\s*=>', source[start + token.end():end])
            if arrow and re.fullmatch(r"\w+", value[1:-1]):
                yield value[1:-1], start + token.end() + arrow.end()


def mutation_arrays(source, masked):
    for match in re.finditer(r'(?:->|::)(' + MUTATIONS + r')\s*\(\s*\[', masked):
        end = closing_delimiter(masked, match.end(), '[', ']')
        yield match, dict(array_entries(source, match.end(), end)), end


def writer_arrays(masked):
    """Change arrays handed to the operation writer (its last argument, when written as an array)."""
    for call in re.finditer(r'\b(?:operationWrite|Operations::(?:apply|issue))\s*\(', masked):
        close, depth, last = closing_delimiter(masked, call.end(), '(', ')'), 0, call.end()
        for index in range(call.end(), close):
            depth += (masked[index] in '([{') - (masked[index] in ')]}')
            if masked[index] == ',' and depth == 0:
                last = index + 1
        if array := re.compile(r'\s*\[').match(masked, last, close):
            yield array, None, closing_delimiter(masked, array.end(), '[', ']')


def property_write(masked, field, receiver=r'\w+'):
    return re.search(r'\$' + receiver + r'->' + field + r'\b' + ASSIGN, masked)


def saved_property_write(masked, field):
    """Avoid counting purely in-memory changes when no save is named on the receiver."""
    return any(re.search(re.escape(m[1]) + r'->save\s*\(', masked)
               for m in re.finditer(r'(\$\w+)->' + field + r'\b' + ASSIGN, masked))


def json_key_sites(source, masked, field, *, guard=False):
    """Literal keys reached through field access, file-local aliases and inline array values."""
    prop = r'->' + field + r'\b'
    aliases = re.findall(r'(\$\w+)\s*=\s*\$\w+' + prop, masked)
    for m in re.finditer(r"""(\$\w+)\s*=\s*\$\w+->(?:getOriginal|getAttribute)\s*\(\s*['"]"""
                         + field + r"""['"]""", source):
        if masked[m.start():m.start() + 1].strip():
            aliases.append(m[1])
    access = prop + ''.join(r'|' + re.escape(alias) + r'\b' for alias in sorted(set(aliases)))
    sites = defaultdict(set)

    def add(key, offset):
        sites[key].add(source.count('\n', 0, offset) + 1)

    for match in re.finditer(r'(?:' + access + r')((?:\s*\[\s*[\'"]\w+[\'"]\s*\])+)', source):
        # A matching access inside a quoted example is not code.
        if masked[match.start():match.start() + 1].strip():
            for key in re.finditer(r"""['"](\w+)['"]""", match[1]):
                add(key[1], match.start(1) + key.start())
    for match in re.finditer(r"""\barray_key_exists\s*\(\s*['"](\w+)['"]\s*,\s*(?:\$\w+)?(?:"""
                             + access + r')', source):
        if masked[match.start():match.start() + 1].strip():
            add(match[1], match.start(1))
    for match in re.finditer(r"""(?:['"]""" + field + r"""['"]\s*=>|""" + prop + ASSIGN + r')\s*\[', source):
        if masked[match.end() - 1] == '[':
            end = closing_delimiter(masked, match.end(), '[', ']')
            for key, offset in array_entries(source, match.end(), end, nested=True):
                add(key, offset)
    if guard:
        # Also catch literal array unions and merges of an existing field or
        # its local alias, without changing the historical metrics definition.
        for pattern in (
            r'(?:' + access + r')\s*\+\s*\[',
            r'\barray_(?:merge|replace)(?:_recursive)?\s*\(\s*(?:\$\w+)?(?:' + access + r')\s*(?:\?\?\s*\[\s*\]\s*)?,\s*\[',
        ):
            for match in re.finditer(pattern, source):
                if masked[match.start():match.start()+1].strip() and masked[match.end()-1] == '[':
                    end = closing_delimiter(masked, match.end(), '[', ']')
                    for key, offset in array_entries(source, match.end(), end, nested=True):
                        add(key, offset)
    return {key: sorted(lines) for key, lines in sites.items()}


def json_keys(source, masked, field):
    return set(json_key_sites(source, masked, field))


def model_writer(source, masked, model_source):
    """Direct model/query writes and writes on variables bound to a named source."""
    writes = r'(?:->|::)(?:save|delete|update|insert|upsert|create|updateOrCreate|firstOrCreate|increment|decrement)\s*\('
    for match in re.finditer(model_source, source):
        if not masked[match.start():match.start() + 1].strip():
            continue
        end = masked.find(';', match.end())
        if re.search(writes, masked[match.start():end if end != -1 else len(masked)]):
            return True
        prefix = masked[masked.rfind(';', 0, match.start()) + 1:match.start()]
        if alias := re.search(r'(\$\w+)\s*=\s*[^;]*$', prefix):
            if re.search(re.escape(alias[1]) + writes, masked):
                return True
    return False


# This ratchet deliberately recognizes ordinary code shapes, not PHP data flow.
# Keep the original transition counters comparable; the guard also counts issue,
# reasons, the revision and the indirect writes that the metrics omit.
OPERATION_REVISIONS = {'transition_revision'}
OPERATION_RECEIVER = r'\$(?:op|operation|current)\b'
OPERATION_FIELDS = {'state', 'safe_code'} | OPERATION_REVISIONS
OPERATION_TABLE = r"\bDB::table\s*\(\s*['\"]domains_operations['\"]"
OPERATION_QUERY = r"\bOperation::|" + OPERATION_TABLE


def operation_write_sites(source):
    source = code_only(source)
    masked = without_strings(source)
    sites = defaultdict(list)
    model_variables = {m[1] or m[2] for m in re.finditer(
        r'\bOperation\s+(\$\w+)|(\$\w+)\s*=\s*Operation::', masked)}
    raw_variables = {m[1] for m in re.finditer(r'(\$\w+)\s*=\s*' + OPERATION_TABLE, source)
                     if masked[m.start():m.start()+1].strip()}

    def receiver_before(offset):
        match = re.search(r'(\$\w+)\s*$', masked[:offset])
        return match[1] if match else ''

    def is_operation(receiver):
        return receiver in model_variables or re.fullmatch(OPERATION_RECEIVER, receiver)

    def add(kind, offset):
        sites[kind].append(source.count('\n', 0, offset) + 1)

    def query_before(offset, pattern=OPERATION_QUERY):
        start = masked.rfind(';', 0, offset) + 1
        return any(masked[m.start():m.start()+1].strip()
                   for m in re.compile(pattern).finditer(source, start, offset))

    # The same literal-array and comment/string handling as reset_metrics.
    for match, fields, end in mutation_arrays(source, masked):
        method = match[1]
        keys = set(fields)
        name = receiver_before(match.start())
        raw = name in raw_variables or query_before(match.start(), OPERATION_TABLE) or (
            query_before(match.start()) and '->toBase()' in masked[masked.rfind(';', 0, match.start())+1:match.start()])
        operation = is_operation(name) or query_before(match.start())
        if 'state' in keys or keys & OPERATION_REVISIONS or ('safe_code' in keys and (raw or operation)):
            add(('raw ' if raw else 'ORM ') + method + ' ' +
                '/'.join(sorted(keys & OPERATION_FIELDS)), match.start())
        # Conditional spreads and forwarding an entire changes array are not
        # top-level literal entries. Track the existing shape as its own kind.
        if operation and not keys & OPERATION_FIELDS:
            if re.search(r'\.\.\.\s*\(\s*\$op->state\b', masked[match.end():end]) or re.match(
                    r'\s*\.\.\.\$changes\b', masked[match.end():end]):
                add('ORM spread changes', match.start())

    # Creation itself is a transition even when the attributes are forwarded or the query chain spans lines.
    for match in re.finditer(r'\b(?:Operation\s*::\s*(?:query\s*\(\s*\)\s*->\s*)?(?:create|insert|upsert|updateOrCreate|firstOrCreate)|new\s+Operation)\s*\(', masked):
        add('issue', match.start())

    for match in re.finditer(r'(\$\w+)->(state|safe_code|transition_revision)\b' + ASSIGN, masked):
        receiver, field = match.groups()
        if re.search(re.escape(receiver) + r'->(?:save|update)\s*\(', masked) or (
                field in OPERATION_REVISIONS and is_operation(receiver)):
            add('assignment ' + field, match.start())

    for match in re.finditer(r'(?:->|::)(update|fill|forceFill)\s*\(\s*(?=[^\s\[])', masked):
        name = receiver_before(match.start())
        if name in raw_variables or query_before(match.start(), OPERATION_TABLE):
            add('raw forwarded ' + match[1], match.start())
        elif is_operation(name) or query_before(match.start()):
            add('ORM forwarded ' + match[1], match.start())

    for match in re.finditer(r"""\bDB::(?:update|statement|unprepared)\s*\(\s*['"]\s*update\s+[`"]?domains_operations\b""",
                             source, re.I):
        if masked[match.start():match.start()+1].strip():
            add('raw SQL update', match.start())

    # Calls with state attributes passed through a helper, not a model method.
    for kind, pattern in (
        ('financial disposition', r'\bContactRecovery::financialDisposition\s*\('),
        ('captured charge completion', r'\bself::save\s*\(\s*\$op\s*,'),
        ('transfer fee disposition', r'\bTransferRejections::saveFee\s*\('),
    ):
        for match in re.finditer(pattern, source):
            if not masked[match.start():match.start()+1].strip():
                continue
            end = closing_delimiter(masked, masked.index('(', match.start()) + 1, '(', ')')
            if re.search(r"""['"]state['"]\s*=>""", source[match.end():end]):
                add(kind, match.start())

    # Local expiry decisions in any file, rather than read-only candidate selection.
    # Operations::ended is the one lease rule; the attempt projections and helpers call it.
    expiry = (r'->(?:lease_expires_at|claimUntil|readUntil)(?:\s*\??->\s*\w+\s*\(\s*\))*\s*(?:<=?|>=?)|\bAcquisitionRetryProof::expiredClaim\s*\(')
    for match in re.finditer(expiry, masked):
        add('local lease check', match.start())
    for kind, pattern in (
        ('lease rule', r'\$lease\s*<=\s*\$now'),
        ('replaceable claim decision', r'->(?:replaceablePreSeal|canClose)\s*\(\$now\)'),
        ('profile step expiry', r'\[\s*["\']lease_until["\']\s*\]\s*\)\s*<='),
    ):
        for match in re.finditer(pattern, source):
            if masked[match.start():match.start()+1].strip():
                add(kind, match.start())

    return dict(sites)


# Count posting calls, not both the attribute assignment and the ensuing save.
# Include the native helper that creates an invoice transaction on auto-pay.
def money_write_sites(source):
    source = code_only(source)
    masked = without_strings(source)
    sites = defaultdict(list)
    imported = dict(imports(source))

    def add(kind, offset):
        sites[kind].append(source.count('\n', 0, offset) + 1)

    for model, table, relation, methods in (
        ('Credit', 'credits', 'credits',
         r'save|saveQuietly|saveMany|update|updateQuietly|delete|deleteQuietly|increment|decrement|create|createQuietly|createMany|insert|insertOrIgnore|upsert|updateOrInsert|updateOrCreate|firstOrCreate'),
        ('InvoiceTransaction', 'invoice_transactions', 'transactions',
         r'save|saveQuietly|saveMany|create|createQuietly|createMany|insert|insertOrIgnore|upsert|updateOrInsert|updateOrCreate|firstOrCreate'),
    ):
        names = {model} | {name for name, target in imported.items() if target == 'App\\Models\\' + model}
        name = r'\b(?:' + '|'.join(map(re.escape, sorted(names))) + r')\b'
        # PHP allows `new Model;` without parentheses.
        origin = (name + r'\s*::|\bnew\s+(?:[\w\\]+\\)?' + name +
                  r'\s*[(;]|->' + relation + r'\s*\(|\bDB::table\s*\(\s*[\'"]' + table + r'[\'"]')
        if model == 'Credit':
            origin += r'|\$\w+\s*\[\s*[\'"]credit[\'"]\s*\]'
        variables = {m[1] for m in re.finditer(name + r'\s+(\$\w+)', masked)}
        if model == 'Credit':
            variables.add('$credit')  # HoldingLocks also supplies this row.
        direct = []
        for match in re.finditer(origin, source):
            if not masked[match.start():match.start()+1].strip():
                continue
            start = masked.rfind(';', 0, match.start()) + 1
            if alias := re.search(r'(\$\w+)\s*=(?!=|>)\s*[^;]*$', masked[start:match.start()]):
                variables.add(alias[1])
            direct.append(match.start())
        for match in re.finditer(r'(?:->|::)(' + methods + r')\s*\(', masked):
            start = masked.rfind(';', 0, match.start()) + 1
            prefix = masked[start:match.start()]
            receiver = re.search(r'(\$\w+)\s*$', prefix)
            if (receiver and receiver[1] in variables) or (
                    not receiver and any(start <= offset < match.start() for offset in direct)):
                add(model + ' ' + match[1], match.start())
        # Literal SQL mutations also bypass the model.
        sql = (r'update|insert\s+(?:ignore\s+)?into|replace\s+into|delete\s+from' if model == 'Credit'
               else r'insert\s+(?:ignore\s+)?into|replace\s+into')
        for match in re.finditer(
                r'\bDB::(?:insert|update|delete|statement|unprepared)\s*\(\s*[\'"]\s*(?:' +
                sql + r')\s+[`"]?' + table + r'\b', source, re.I):
            if masked[match.start():match.start()+1].strip():
                add(model + ' raw SQL', match.start())
    helpers = {'ExtensionHelper'} | {name for name, target in imported.items()
                                     if target == 'App\\Helpers\\ExtensionHelper'}
    for match in re.finditer(r'\b(?:' + '|'.join(map(re.escape, sorted(helpers))) +
                             r')::addPayment\s*\(', masked):
        add('InvoiceTransaction addPayment', match.start())
    return dict(sites)


# Stored waits in tests: tests/Support/stored-waits.php owns the stored pairs and their facts.
# A wait test proves an action through checkedWait or refusedWait, or a fixture phase checks the
# wait it leaves. These shapes are ordinary code, not a call graph; tests/test_metrics.py freezes them.
# The stored wait 'waiting' and the retired wait names (still the domain and request words) count wherever they
# appear. tests/test_metrics.py lists by name the files where 'waiting' is another vocabulary's ordinary word.
WAIT_STATES = {'waiting', 'awaiting_payment', 'awaiting_code'}
WAIT_INPUTS = {'epp', 'code_saved_at', 'paid_at', 'code_cleared'}
# Checkout, bill, payment, code input, worker or engine run, pay check and recovery calls that leave or move a wait.
WAIT_ACTIONS = (r'(?:->|::)(paymentAccepted|submitCode|execute|run|holdUnclaimed|operation|addPayment|retireUnpaid'
                r'|creditRetired|stop)\s*\(|->(invoice)\s*\(\s*\$|(?<!function )\b(commerce(?:Legacy)?Checkout)\s*\(')
WAIT_SEAMS = ('transfer-fixture.php', 'transfer-input-fixture.php')
# An attempted action inside one balanced checkedAttempt call is proved by its consumers' observations.
CHECKED_ATTEMPT = r'(?<!function )\bcheckedAttempt\s*\('
LEDGER_NAMES = r'domains_operation_(?:attempts|steps|evidence)'
LEDGER_TABLE = r"""(?:OperationSchema::(?:ATTEMPTS|STEPS|EVIDENCE)|['"]""" + LEDGER_NAMES + r"""['"])"""
LEDGER_WRITE = r'->(?:insert\w*|update\w*|upsert|delete|increment|decrement|truncate)\s*\('


def wait_checkpoints(source):
    """Return used StoredWait checkpoints (checked, or the expected wait of a checked action) and loose ones."""
    masked = without_strings(code_only(source))
    spans = [(m.end(), closing_delimiter(masked, m.end(), '(', ')'))
             for m in re.finditer(r'(?<!function )\b(?:checkedWait|refusedWait)\s*\(', masked)]
    checked, loose = 0, []
    for match in re.finditer(r'\bStoredWait::(?!seed\b)\w+\s*\(', masked):
        end = closing_delimiter(masked, match.end(), '(', ')')
        if re.match(r'\s*->\s*check\s*\(', masked[end + 1:]) or any(
                start <= match.start() and not masked[start:match.start()].strip() for start, _ in spans):
            checked += 1
        else:
            loose.append(match.start())
    return checked, loose, spans


def statement_end(masked, start):
    """The first ';' after start outside nested delimiters, so a closure's own statements stay inside the statement."""
    depth = 0
    for token in re.finditer(r'[(\[{]|[)\]}]|;', masked[start:]):
        if token[0] == ';' and depth <= 0:
            return start + token.start()
        depth += 1 if token[0] in '([{' else -1 if token[0] != ';' else 0
    return len(masked)


def attempt_spans(masked):
    """The argument span of each balanced checkedAttempt call; an unclosed call proves nothing."""
    spans = []
    for match in re.finditer(CHECKED_ATTEMPT, masked):
        try:
            spans.append((match.end(), closing_delimiter(masked, match.end(), '(', ')')))
        except ValueError:
            pass
    return spans


def wait_sites(source):
    source = code_only(source)
    masked = without_strings(source)
    sites = defaultdict(list)

    def add(kind, offset):
        sites[kind].append(source.count('\n', 0, offset) + 1)

    for token in re.finditer(STRING, source):
        if token[0][1:-1] in WAIT_STATES:
            add('wait literal', token.start())
    sites['seed'] = [source.count('\n', 0, m.start()) + 1 for m in re.finditer(r'\bStoredWait::seed\s*\(', masked)]
    for match in re.finditer(r'\bDB::table\s*\(\s*' + LEDGER_TABLE, source):
        end = statement_end(masked, match.start())
        add('ledger write' if re.search(LEDGER_WRITE, masked[match.start():end]) else 'ledger read', match.start())
    raw_sql = r"""\bDB::(?:insert|update|delete|statement)\s*\(\s*['"][^'"]*""" + LEDGER_NAMES
    for match in re.finditer(raw_sql, source, re.I):
        add('ledger write', match.start())
    for match, _, end in [*mutation_arrays(source, masked), *writer_arrays(masked)]:
        for key, offset in array_entries(source, match.end(), end, nested=True):
            if key in WAIT_INPUTS:
                add('input write', offset)
    for match in re.finditer(r"""\[\s*['"](\w+)['"]\s*\]""" + ASSIGN, source):
        if match[1] in WAIT_INPUTS and masked[match.start()] == '[':
            add('input write', match.start())
    for match in re.finditer(r'\bunset\s*\(', masked):
        end = closing_delimiter(masked, match.end(), '(', ')')
        for key in re.finditer(r"""\[\s*['"](\w+)['"]\s*\]""", source[match.end():end]):
            if key[1] in WAIT_INPUTS:
                add('input write', match.end() + key.start())
    _, loose, spans = wait_checkpoints(source)
    for offset in loose:
        add('loose checkpoint', offset)
    spans = spans + attempt_spans(masked)
    # A wait file, or a file that proves attempts with checkedAttempt, counts every action outside a checked span.
    if 'StoredWait' in masked or re.search(CHECKED_ATTEMPT, masked) or any(seam in source for seam in WAIT_SEAMS):
        for match in re.finditer(WAIT_ACTIONS, masked):
            if not any(start <= match.start() < end for start, end in spans):
                add('unchecked ' + next(name for name in match.groups() if name), match.start())
    return {kind: lines for kind, lines in sites.items() if lines}


OPERATION_MODEL = 'Domains/Models/Operation.php'
MODEL_HOOK = r'\bstatic::(?:saving|saved|creating|created|updating|updated|deleting|deleted)\s*\('


def operation_hooks(sources):
    """Save hooks the Operation model registers itself or through a trait no other model uses."""
    model = sources.get(OPERATION_MODEL)
    if model is None:
        return 0
    masked = without_strings(code_only(model))
    used = re.search(r'\bclass\s+Operation\b[^{]*\{\s*use\s+([^;]+);', masked)
    traits = {name.strip() for name in used[1].split(',')} if used else set()
    shared = {name for path, source in sources.items() if path != OPERATION_MODEL and path.startswith('Domains/Models/')
              for name in traits if re.search(r'\buse\s+[^;]*\b' + name + r'\s*[,;]', without_strings(code_only(source)))}
    files = [model] + [sources.get(f'Domains/Models/{name}.php', '') for name in sorted(traits - shared)]
    return sum(len(re.findall(MODEL_HOOK, without_strings(code_only(source)))) for source in files)


def operation_writer(source):
    """Saves of operation rows: an operation model's save methods, or a write on an operation query."""
    source = code_only(source)
    masked = without_strings(source)
    variables = {m[1] or m[2] for m in re.finditer(r'\bOperation\s+(\$\w+)|(\$\w+)\s*=\s*Operation::', masked)}
    for match in re.finditer(r'(\$\w+)->(?:update|save|saveQuietly|fill|forceFill|delete)\s*\(', masked):
        if match[1] in variables or re.fullmatch(OPERATION_RECEIVER, match[1]):
            return True
    for match in re.finditer(r'(?:->|::)(?:update|insert|upsert|delete|increment|decrement)\s*\(', masked):
        statement = source[masked.rfind(';', 0, match.start()) + 1:match.start()]
        if re.match(r'\s*(?:return\s+|if\s*\(\s*!?|\$\w+\s*=\s*)?(?:' + OPERATION_QUERY + ')', statement):
            return True
    return False


def reset_metrics(sources):
    metrics = Counter({name: 0 for name in INTERNAL_COUNTERS})
    metrics['Authority/operation save hooks'] = operation_hooks(sources)
    metrics['Authority/operation writer files'] = sum(
        1 for path, source in sources.items() if path.startswith('Domains/') and path != OPERATION_MODEL and operation_writer(source))
    keys = {field: set() for field in JSON_FIELDS}
    for source in sources.values():
        masked = without_strings(source)
        mutations = list(mutation_arrays(source, masked))
        # State transitions, not initial state in create() or mutations of display-only clones.
        if any('state' in fields and match[1] in {'update', 'fill', 'forceFill'}
               for match, fields, _ in mutations) or saved_property_write(masked, 'state'):
            metrics['Authority/state writer files'] += 1
        if any('safe_code' in fields and re.match(r"""\s*(?:[^,;]*?\?(?:[^,;:]*:)?\s*)?['"]stale_claim['"]""",
                   source[fields['safe_code']:end]) for _, fields, end in mutations):
            metrics['Authority/stale claim reason writer files'] += 1
        if model_writer(source, masked, CREDIT_SOURCE) or property_write(masked, 'amount', 'credit') or any(
                'amount' in fields and re.search(r'\$credit$', masked[:match.start()])
                for match, fields, _ in mutations):
            metrics['Money/credit writer files'] += 1
        if any('provider_expires_at' in fields for _, fields, _ in mutations) or saved_property_write(masked, 'provider_expires_at'):
            metrics['Holding/expiry writer files'] += 1
        if model_writer(source, masked, SETTINGS_SOURCE):
            metrics['Ownership/settings writer files'] += 1
        if any(masked[m.start():m.start() + 1].strip() for m in EXTERNAL_TABLE.finditer(source)):
            metrics['Ownership/external table reader files'] += 1
        for field in JSON_FIELDS:
            keys[field].update(json_keys(source, masked, field))
    metrics.update({f'JSON keys/{field}': len(values) for field, values in keys.items()})
    return metrics


def source_files(root):
    """External source trees only; never follow vendor, local configuration or generated trees."""
    for directory, folders, files in os.walk(root):
        folders[:] = sorted(name for name in folders if not name.startswith('.')
                            and name not in {'node_modules', 'storage', 'local-config', 'test-results'}
                            and (name != 'vendor' or Path(directory).name == 'views'))
        for name in sorted(files):
            path = Path(directory) / name
            if path.suffix in SOURCE_SUFFIXES and not path.is_symlink():
                yield path, path.read_text(encoding='utf-8')


def external_metrics(landing_root, stripe_root, tables):
    result = dict.fromkeys(EXTERNAL_COUNTERS)
    namespace = r'Paymenter\\+Extensions\\+Servers\\+Domains\\+'
    table_names = re.compile(r'\b(?:' + '|'.join(sorted(DOMAINS_TABLES | tables)) + r')\b')
    if landing_root is not None:
        app = landing_root / 'apps/paymenter'
        if not (app / 'extensions').is_dir():
            raise ValueError(f'Missing Landing extensions in {app}')
        production = total = 0
        for folder in ('extensions', 'theme', 'scripts', 'tests', 'ops'):
            for path, raw in source_files(app / folder):
                source = code_only(raw) if path.suffix == '.php' else raw
                has_table = bool(table_names.search(source))
                total += has_table or bool(re.search(namespace, source))
                production += has_table and folder in {'extensions', 'theme'}
        result['Landing/production table reference files'] = production
        result['Landing/files naming Domains internals'] = total
    if stripe_root is not None:
        extension = stripe_root / 'extension/AeStripe'
        if not extension.is_dir():
            raise ValueError(f'Missing AE Stripe extension in {stripe_root}')
        count = 0
        for path, raw in source_files(extension):
            if path.suffix != '.php':
                continue
            source = code_only(raw)
            class_name = re.compile(r"""['"]\\*""" + namespace + r"""\w+(?:\\+\w+)*['"]""")
            literals = [m for m in re.finditer(STRING, source) if class_name.fullmatch(m[0])]
            count += len(literals)
            # A constant holding a class-name string can be used at several lookup sites.
            constants = {m[1] for m in re.finditer(r'\bconst\s+(\w+)\s*=\s*(' + STRING + r')', source)
                         if class_name.fullmatch(m[2])}
            for m in re.finditer(r'\b(?:class_exists|app|ReflectionClass|ReflectionMethod)\s*\(\s*self::(\w+)', without_strings(source)):
                count += m[1] in constants
            scope = {'': ''} | dict(imports(source))
            for m in re.finditer(r'\bReflection(?:Class|Method)\s*\(\s*([\w\\]+)::class', without_strings(source)):
                count += relative_class(m[1], scope).startswith(NAMESPACE)
        result['AE Stripe/dynamic Domains references'] = count
    return result



def measure(root, landing_root=None, stripe_root=None):
    metrics = Counter({
        'Registrar boundary/provider references outside Registrars': 0,
        'Registrar boundary/provider name comparisons outside Registrars': 0,
        'Registrar boundary/Registrars files importing other Domains code': 0,
        'Production PHP/lines': 0,
        'Types/class_alias calls': 0,
        'Tests/lines': 0,
        'Schema/columns': 0,
        'Schema/indexes': 0,
    })
    sources, namespaces, scopes, constants = {}, {}, {}, {}
    by_name = defaultdict(set)
    direct = Counter()
    for file in sorted((root / 'Domains').rglob('*.php')):
        path = file.relative_to(root).as_posix()
        parts = Path(path).parts
        raw = file.read_text(encoding='utf-8')
        source = code_only(raw)
        masked = without_strings(source)
        lines = len(raw.splitlines())
        if parts[1] != 'Registrars':
            metrics['Registrar boundary/provider references outside Registrars'] += len(
                re.findall(r'\bRegistrars\\(?:Enom|NameSilo)\\', masked))
            metrics['Registrar boundary/provider name comparisons outside Registrars'] += len(
                re.findall(COMPARE + r'\s*' + PROVIDER + '|' + PROVIDER + r'\s*' + COMPARE, source))
        elif any(target.startswith(NAMESPACE) and not target.startswith(NAMESPACE + 'Registrars\\')
                 for _, target in imports(source)):
            metrics['Registrar boundary/Registrars files importing other Domains code'] += 1
        if parts[1] == 'resources':
            continue

        group = parts[1] if len(parts) > 2 else '(root)'
        for label in ('Production PHP', f'Production PHP/{group}'):
            metrics[f'{label}/lines'] += lines
        direct[file.parent.relative_to(root).as_posix()] += 1

        sources[path] = source
        namespace = re.search(r'\bnamespace\s+([\w\\]+)\s*;', masked)
        scopes[path] = {'': namespace[1] if namespace else ''} | dict(imports(source))
        aliases = len(re.findall(r'\bclass_alias\s*\(', masked))
        metrics['Types/class_alias calls'] += aliases
        if aliases:
            by_name[file.stem].add(path)
        for declaration in TYPE.finditer(masked):
            kind, name = declaration.groups()
            qualified = '\\'.join(filter(None, (scopes[path][''], name)))
            namespaces[qualified] = path
            constants[qualified] = table_constants(source)
            by_name[name].add(path)
            end = closing_delimiter(masked, declaration.end())
            length = masked.count('\n', declaration.start(), end) + 1
            if kind == 'class' and length > 350:
                metrics[f'Classes over 350 lines/{path} ({name})'] = length

    for directory, count in direct.items():
        if count > 40:
            metrics[f'Directories over 40 direct PHP files/{directory}'] = count
    duplicates = {}
    for name, paths in by_name.items():
        if len(paths) < 2:
            continue
        providers = {path.split('/')[2] for path in paths if path.startswith('Domains/Registrars/')}
        if {'Enom', 'NameSilo'} <= providers:
            continue
        duplicates[f'Duplicated type basenames/{name}'] = sorted(paths)
    metrics['Types/duplicated basenames'] = len(duplicates)

    tables = schema_metrics(sources, namespaces, scopes, constants)
    metrics['Schema/tables'] = len(tables)
    for table, (columns, indexes) in tables.items():
        metrics[f'Schema/{table}/columns'] = columns
        metrics[f'Schema/{table}/indexes'] = indexes
        metrics['Schema/columns'] += columns
        metrics['Schema/indexes'] += indexes

    for path in (root / 'tests').rglob('*'):
        if path.is_file() and path.suffix in {'.php', '.py', '.js', '.mjs', '.cjs', '.ts'}:
            metrics['Tests/lines'] += len(path.read_text(encoding='utf-8').splitlines())
    return dict(metrics) | duplicates | reset_metrics(sources) | external_metrics(landing_root, stripe_root, set(tables))


def display(value):
    if value is None:
        return 'unavailable'
    return ', '.join(value) if isinstance(value, list) else str(value)


def report(current, base=None):
    if base is None:
        return '\n'.join(f'{name}: {display(value)}'
                         for name, value in sorted(current.items()))
    lines = []
    for name in sorted(current.keys() | base.keys()):
        old, new = base.get(name), current.get(name)
        if isinstance(old, list) or isinstance(new, list):
            before, after = set(old or []), set(new or [])
            lines.extend(f'{name}: - {item}' for item in sorted(before - after))
            lines.extend(f'{name}: + {item}' for item in sorted(after - before))
        elif name in RESET_COUNTERS:
            delta = f' ({new-old:+d})' if old is not None and new is not None else ''
            lines.append(f'{name}: {display(old)} -> {display(new)}{delta}')
        elif old != new:
            delta = (new or 0) - (old or 0)
            before = old if old is not None else 'absent'
            after = new if new is not None else 'absent'
            lines.append(f'{name}: {before} -> {after} ({delta:+d})')
    return '\n'.join(lines) or 'No metric changes.'


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--root', type=Path, default=ROOT, help='tree to measure (default: script checkout)')
    parser.add_argument('--landing-root', type=Path, help='optional Landing repository checkout')
    parser.add_argument('--stripe-root', type=Path, help='optional AE Stripe repository checkout')
    output = parser.add_mutually_exclusive_group()
    output.add_argument('--json', action='store_true', help='emit the report as JSON')
    output.add_argument('--compare', type=Path, metavar='BASE_JSON', help='report changes from a saved JSON report')
    args = parser.parse_args()
    try:
        current = measure(args.root, args.landing_root, args.stripe_root)
        if args.json:
            print(json.dumps(current, indent=2, sort_keys=True))
        else:
            base = json.loads(args.compare.read_text(encoding='utf-8')) if args.compare else None
            print(report(current, base))
    except (OSError, ValueError, KeyError, TypeError) as error:
        parser.exit(1, f'metrics: {error}\n')


if __name__ == '__main__':
    main()
