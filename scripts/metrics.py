#!/usr/bin/env python3
# MIT, Copyright (c) 2026 Autonomic Engineering.
"""Measure a Domains source tree without loading PHP or connecting to a database."""

import argparse
from collections import Counter, defaultdict
import json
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
WRITE = r'->\s*(?:insert(?:GetId|OrIgnore)?|upsert|update(?:OrInsert|OrCreate|Quietly)?|delete(?:Quietly)?|truncate|increment|decrement|save(?:Quietly)?|forceDelete|restore|create(?:Quietly)?|firstOrCreate|forceCreate)\s*\('
PROVIDER = r"""['"](?:enom|namesilo)['"]"""
COMPARE = r'(?:===|!==|==|!=|<=>)'
# Each probe counts distinct matching source lines. These are indicators of repeated
# decisions and literals, with the same pattern applied in both revisions.
PROBES = {
    'never sent': r'\bfunction\s+\w*unsent\w*\s*\(',
    'money moved': r"""\b(?:status[^\n;]{0,60}(?:status::(?:failed|succeeded|processing)|['"]paid['"])|function\s+\w*moneyMoved\w*\s*\()""",
    'renewable statuses': r"""\[(?=[^\]\n]*['"]active['"])(?=[^\]\n]*['"]expired['"])(?=[^\]\n]*['"]grace['"])[^\]\n]*\]""",
    'lease live': r"""\b(?:lease_expires_at|lease_until|leaseUntil|lease)\s*(?:<=?(?!=)|>=?)\s*[^=]|['"]lease_(?:expires_at|until)['"]\s*,\s*['"][<>]=?['"]""",
    'send timing literals': r"""['"]\+(?:25|360) seconds['"]|\b25_?000\b|(?:interval|seconds)\b[^;\n]*\b86_?400\b""",
    'term range literals': r"""\b(?:years|term)\s*(?:[<>]=?)\s*10\b|\b(?:addYears|range)\([^;\n]*,\s*10\)|['"]\+10 years['"]""",
    'days left': r'\bdiffInDays\s*\(|daysLeft\s*:\s*[^;\n]*\bintdiv\s*\(',
    'money formatters': r'\bfunction\s+money\s*\(|\bnumber_format\s*\([^;\n]*(?:/ ?100\b|, *[24]\b)',
}
PROBES = {name: re.compile(pattern, re.I) for name, pattern in PROBES.items()}


TARGETS = (
    ('Registered tables', 'Schema/tables', '6'),
    ('Logical columns', 'Schema/columns', '<= 56'),
    ('Production PHP lines', 'Production PHP/lines', '<= 33,000'),
    ('Folders over 40 direct PHP files', 'Directories over 40 direct PHP files/', '0'),
    ('Classes over 350 lines', 'Classes over 350 lines/', '0'),
    ('Provider-name comparisons outside Registrars',
     'Registrar boundary/provider name comparisons outside Registrars', '0'),
    ('Provider class references outside Registrars',
     'Registrar boundary/provider references outside Registrars', '0'),
    ('Registrar files importing feature code',
     'Registrar boundary/Registrars files importing other Domains code', '0'),
    ('class_alias calls', 'Types/class_alias calls', '0'),
    ('Duplicated type basenames', 'Types/duplicated basenames', '0'),
)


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


def writer_tables(source, scope, model_tables, constants):
    """Match literal/constant DB chains and static or locally typed model writes."""
    for match in re.finditer(r'\bDB::table\s*\(\s*([^,)\n]+)\)[^;]*?' + WRITE, source):
        argument = match[1].strip()
        literal = re.fullmatch(r"""['"](domains_\w+)['"]""", argument)
        if literal:
            yield literal[1]
        elif '::' in argument:
            name, constant = argument.split('::', 1)
            owner = scope[''] + '\\' + scope['self'] if name == 'self' else relative_class(name, scope)
            table = constants.get(owner, {}).get(constant)
            if table:
                yield table

    for match in re.finditer(r'(?<![\w\\])([\\\w]+)::\w+\s*\((?=[^;]*?' + WRITE + ')', source):
        table = model_tables.get(relative_class(match[1], scope))
        if table:
            yield table
    for match in re.finditer(r'(?<![\w\\])([\\\w]+)::(?:create|createQuietly|forceCreate|insert|insertOrIgnore|upsert|updateOrCreate|firstOrCreate|destroy)\s*\(', source):
        table = model_tables.get(relative_class(match[1], scope))
        if table:
            yield table
    for match in re.finditer(r'([\w\\]+)\s+(\$\w+)\b', source):
        table = model_tables.get(relative_class(match[1], scope))
        if table and re.search(re.escape(match[2]) + r'\b(?=\s*->)[^;]*?' + WRITE, source):
            yield table


def measure(root):
    metrics = Counter({
        'Registrar boundary/provider references outside Registrars': 0,
        'Registrar boundary/provider name comparisons outside Registrars': 0,
        'Registrar boundary/Registrars files importing other Domains code': 0,
        'Production PHP/files': 0,
        'Production PHP/lines': 0,
        'Types/class_alias calls': 0,
        'Tests/files': 0,
        'Tests/lines': 0,
        'Schema/columns': 0,
        'Schema/indexes': 0,
    })
    inventories = {}
    sources, namespaces, scopes, constants, models = {}, {}, {}, {}, {}
    types, by_name = {}, defaultdict(set)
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
        for name, pattern in PROBES.items():
            metrics[f'Decision probes/{name}'] += len({source.count('\n', 0, match.start())
                                                      for match in pattern.finditer(source)})
        if parts[1] == 'resources':
            continue

        group = parts[1] if len(parts) > 2 else '(root)'
        for label in ('Production PHP', f'Production PHP/{group}'):
            metrics[f'{label}/files'] += 1
            metrics[f'{label}/lines'] += lines
        direct[file.parent.relative_to(root).as_posix()] += 1

        sources[path] = source
        namespace = re.search(r'\bnamespace\s+([\w\\]+)\s*;', masked)
        scopes[path] = {'': namespace[1] if namespace else '', 'self': file.stem} | dict(imports(source))
        aliases = len(re.findall(r'\bclass_alias\s*\(', masked))
        metrics['Types/class_alias calls'] += aliases
        if aliases:
            by_name[file.stem].add(path)
        types[path] = []
        for declaration in TYPE.finditer(masked):
            kind, name = declaration.groups()
            qualified = '\\'.join(filter(None, (scopes[path][''], name)))
            types[path].append(qualified)
            namespaces[qualified] = path
            constants[qualified] = table_constants(source)
            by_name[name].add(path)
            end = closing_delimiter(masked, declaration.end())
            length = masked.count('\n', declaration.start(), end) + 1
            if kind == 'class' and length > 350:
                metrics[f'Classes over 350 lines/{path} ({name})'] = length
            table = re.search(r"""\$table\s*=\s*['"](domains_\w+)['"]""", source[declaration.end():end])
            if table:
                models[qualified] = table[1]

    for directory, count in direct.items():
        if count > 40:
            metrics[f'Directories over 40 direct PHP files/{directory}'] = count
    for name, paths in by_name.items():
        if len(paths) > 1:
            inventories[f'Duplicated type basenames/{name}'] = sorted(paths)
    metrics['Types/duplicated basenames'] = sum(len(paths) > 1 for paths in by_name.values())

    tables = schema_metrics(sources, namespaces, scopes, constants)
    writers = defaultdict(set)
    for path, source in sources.items():
        if types[path]:
            for table in set(writer_tables(source, scopes[path], models, constants)).intersection(tables):
                writers[table].update(types[path])
    metrics['Schema/tables'] = len(tables)
    for table, (columns, indexes) in tables.items():
        metrics[f'Schema/{table}/columns'] = columns
        metrics[f'Schema/{table}/indexes'] = indexes
        metrics['Schema/columns'] += columns
        metrics['Schema/indexes'] += indexes
        metrics[f'Writer classes (heuristic)/{table}/count'] = len(writers[table])
        if writers[table]:
            inventories[f'Writer classes (heuristic)/{table}/classes'] = sorted(writers[table])

    for path in (root / 'tests').rglob('*'):
        if path.is_file() and path.suffix in {'.php', '.py', '.js', '.mjs', '.cjs', '.ts'}:
            metrics['Tests/files'] += 1
            metrics['Tests/lines'] += len(path.read_text(encoding='utf-8').splitlines())
    return dict(metrics) | inventories


def report(current, base=None):
    if base is None:
        return '\n'.join(f'{name}: {", ".join(value) if isinstance(value, list) else value}'
                         for name, value in sorted(current.items()))
    lines = []
    for name in sorted(current.keys() | base.keys()):
        old, new = base.get(name), current.get(name)
        if isinstance(old, list) or isinstance(new, list):
            before, after = set(old or []), set(new or [])
            lines.extend(f'{name}: - {item}' for item in sorted(before - after))
            lines.extend(f'{name}: + {item}' for item in sorted(after - before))
        elif old != new:
            delta = (new or 0) - (old or 0)
            before = old if old is not None else 'absent'
            after = new if new is not None else 'absent'
            lines.append(f'{name}: {before} -> {after} ({delta:+d})')
    return '\n'.join(lines) or 'No metric changes.'


def report_targets(current):
    lines = ['Design targets (end of Phase 2)']
    for label, key, target in TARGETS:
        measured = sum(name.startswith(key) for name in current) if key.endswith('/') else current[key]
        lines.append(f'{label}: {measured:,} (target {target})')
    return '\n'.join(lines)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--root', type=Path, default=ROOT, help='tree to measure (default: script checkout)')
    output = parser.add_mutually_exclusive_group()
    output.add_argument('--json', action='store_true', help='emit the report as JSON')
    output.add_argument('--compare', type=Path, metavar='BASE_JSON', help='report changes from a saved JSON report')
    args = parser.parse_args()
    try:
        current = measure(args.root)
        if args.json:
            print(json.dumps(current, indent=2, sort_keys=True))
        else:
            base = json.loads(args.compare.read_text(encoding='utf-8')) if args.compare else None
            print(report_targets(current), report(current, base), sep="\n\n")
    except (OSError, ValueError, KeyError, TypeError) as error:
        parser.exit(1, f'metrics: {error}\n')


if __name__ == '__main__':
    main()
