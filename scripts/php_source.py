# MIT, Copyright (c) 2026 Autonomic Engineering.
"""Lexical helpers for PHP source: blank comments and strings, find delimiters, statement bounds and literal array keys."""

from functools import cache
import re

STRING = r"'(?:\\.|[^'\\])*'" + r'|"(?:\\.|[^"\\])*"'
LEXICAL = re.compile(STRING + r'|/\*.*?\*/|//[^\n]*|#(?!\[)[^\n]*', re.S)


def blank(match):
    text = match[0]
    return ' ' * len(text) if '\n' not in text else re.sub(r'[^\n]', ' ', text)


# Several checks scan each file, so its blanked text is kept.
@cache
def code_only(source):
    return LEXICAL.sub(lambda match: match[0] if match[0][0] in "'\"" else blank(match), source)


@cache
def without_strings(source):
    return re.sub(STRING, blank, source)


def closing_delimiter(source, start, opening='{', closing='}'):
    depth = 1
    for token in re.finditer(re.escape(opening) + '|' + re.escape(closing), source[start:]):
        depth += 1 if token[0] == opening else -1
        if depth == 0:
            return start + token.start()
    raise ValueError('Unclosed declaration')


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


def statement_start(masked, end):
    """Where the statement holding END starts: after the nearest ;, { or } outside the brackets the statement opens."""
    depth = 0
    for index in range(end - 1, -1, -1):
        char = masked[index]
        if char in ')]':
            depth += 1
        elif char in '([':
            depth = max(depth - 1, 0)
        elif char in ';{}' and depth == 0:
            return index + 1
    return 0


def statement_end(masked, start):
    """The first ';' after start outside nested delimiters, so a closure's own statements stay inside the statement."""
    depth = 0
    for token in re.finditer(r'[(\[{]|[)\]}]|;', masked[start:]):
        if token[0] == ';' and depth <= 0:
            return start + token.start()
        depth += 1 if token[0] in '([{' else -1 if token[0] != ';' else 0
    return len(masked)
