# MIT, Copyright (c) 2026 Autonomic Engineering.
"""Lexical helpers for PHP source: blank comments and strings, find delimiters and literal array keys."""

import re

STRING = r"'(?:\\.|[^'\\])*'" + r'|"(?:\\.|[^"\\])*"'
LEXICAL = re.compile(STRING + r'|/\*.*?\*/|//[^\n]*|#(?!\[)[^\n]*', re.S)


def blank(match):
    text = match[0]
    return ' ' * len(text) if '\n' not in text else re.sub(r'[^\n]', ' ', text)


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
