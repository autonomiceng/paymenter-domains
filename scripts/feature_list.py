#!/usr/bin/env python3
"""Refuse a branch that loses a feature of docs/features.md, or its check, without the owner's recorded yes.

A feature is one line, `- area.name: what a person can do.` Its check is an assertion under tests/ whose message starts
with `area.name: `. The branch is compared with its merge base with the base ref (origin/main by default), as CI checks
a pull request. It also names the features whose test files the branch changed: a check can be weakened and keep its id.
"""
import argparse
from pathlib import Path
import re
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[1]
LIST = 'docs/features.md'
TESTS = 'tests'
UNTESTED = ' (no test yet)'
ID = r'[a-z]+\.[a-z][a-z-]*'
FEATURE = re.compile(rf'- ({ID}): (\S.*)')
# Laravel's model events have the same form: 'eloquent.saved: '.
CHECK = re.compile(rf'''['"`](?!eloquent\.)({ID}): ''')
# A block comment, not a path in quotes such as 'tests/*.php'.
BLOCK_COMMENT = re.compile(r'''(?<![\w'"`*/.-])/\*.*?\*/''', re.DOTALL)
APPROVAL = re.compile(rf'- \d{{4}}-\d\d-\d\d ({ID}): .+ Owner: ".+" Why: .+')
ENTRY = '- <date> {}: <what changed>. Owner: "<their words>" Why: <reason>'


def parse(text):
    """The listed features by id, the approved entries, and lines in neither form or with an id used before."""
    listed, _, approved = text.partition('\n## Approved changes\n')
    lines = [line for line in listed.splitlines() if line.startswith('- ')]
    features, wrong = {}, []
    for line in lines:
        if (match := FEATURE.fullmatch(line)) and match[1] not in features:
            features[match[1]] = match[2]
        else:
            wrong.append(line)
    return features, {line for line in approved.splitlines() if APPROVAL.fullmatch(line)}, wrong


def find_checks(root):
    """Each id in the message of an assertion, with the test files that have it. A comment is not a check."""
    checks = {}
    for path in sorted((root/TESTS).rglob('*')):
        if path.suffix in ('.php', '.mjs', '.py') and path.name != 'test_feature_list.py':
            for line in BLOCK_COMMENT.sub('', path.read_text()).splitlines():
                if not line.lstrip().startswith(('//', '#')):
                    for name in CHECK.findall(line):
                        checks.setdefault(name, set()).add(path.relative_to(root).as_posix())
    return checks


def refusals(base, head, checks):
    """One message per problem, each with its fix. base and head are the text of the list."""
    before, old, _ = parse(base)
    now, entries, malformed = parse(head)
    approved = {APPROVAL.fullmatch(entry)[1] for entry in entries - old}
    problems = [f'"{line}" is not in the form "- area.name: What a person can do.", with an id of its own. Correct it.' for line in malformed]
    for name, text in now.items():
        if name not in checks and not text.endswith(UNTESTED):
            problems.append(f'{name} has no check. Restore the assertion under {TESTS} that tries it, or start the message '
                            f'of one that does with "{name}: ". A new feature may end in "{UNTESTED.strip()}".')
        elif name in checks and text.endswith(UNTESTED):
            problems.append(f'{name} has a check. Take "{UNTESTED.strip()}" off its line.')
    for name in sorted(checks.keys() - now.keys()):
        problems.append(f'{", ".join(sorted(checks[name]))} checks {name}, which is not listed. Correct the id, add its '
                        'line, or take the id out of the message if the feature is gone.')
    for name, text in before.items():
        if name in approved or now.get(name) in (text, text.removesuffix(UNTESTED)):
            continue
        lost = 'gone' if name not in now else 'now without a test' if now[name] == text + UNTESTED else 'reworded'
        problems.append(f'{name} is {lost}. Put back the feature, its line "- {name}: {text}" and its check. If the owner agreed '
                        f'to the change, add this line under Approved changes: {ENTRY.format(name)}')
    return problems


def git(*args, root, check=True):
    return subprocess.run(['git', *args], cwd=root, check=check, capture_output=True, text=True).stdout


def main(argv=None, root=ROOT):
    parser = argparse.ArgumentParser(description="Refuse a branch that loses a listed feature without the owner's recorded yes.")
    parser.add_argument('base', nargs='?', default='origin/main', help='the ref the branch is checked against (default origin/main)')
    base = parser.parse_args(argv).base
    start = git('merge-base', base, 'HEAD', root=root).strip()
    head, checks = (root/LIST).read_text(), find_checks(root)
    # Empty when the base has no list yet.
    problems = refusals(git('show', f'{start}:{LIST}', root=root, check=False), head, checks)
    for problem in problems:
        print(f'Feature list refused: {problem}', file=sys.stderr)
    changed = set(git('diff', '--name-only', '--no-renames', start, root=root).splitlines())
    for path in sorted(changed & set().union(*checks.values())):
        names = ', '.join(sorted(name for name, paths in checks.items() if path in paths))
        print(f'Review by hand: this branch changes {path}, which checks {names}.')
    if not problems:
        print(f'Feature list: {len(parse(head)[0])} features checked against {base}.')
    return 1 if problems else 0


if __name__ == '__main__':
    sys.exit(main())
