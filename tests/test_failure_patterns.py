# MIT, Copyright (c) 2026 Autonomic Engineering.
"""Tripwire for literal exception-message matches and silent Throwable catch-alls.

BASELINE records today's per-file (sentence matches, silent catch-alls), relative to Domains/.
Lower entries when counts fall and remove them at zero; never raise or add an entry to pass.
This checks common source forms, not arbitrary message aliases.
"""
from pathlib import Path
import re
import unittest

ROOT = Path(__file__).resolve().parents[1]
BASELINE = {
    'Admin/Pages/RegistrarSetup.php': (0, 1), 'Admin/Resources/OperationResource.php': (0, 1),
    'Admin/Resources/TldResource/Pages/Concerns/TldSalesPage.php': (0, 1),
    'Admin/Support/DefaultNameservers.php': (0, 1),
    'Admin/Support/DemoTag.php': (0, 1), 'Staff/Holdings/DepartedHistory.php': (0, 1),
    'Admin/Support/DepartedPage.php': (0, 1), 'Admin/Actions/DepartureConfirm.php': (0, 1),
    'Admin/Support/Facts.php': (0, 1),
    'Staff/Requests/Labels.php': (0, 1), 'Staff/Requests/ManagementCheck.php': (0, 1),
    'Staff/Settings/RegistrarFacts.php': (0, 2), 'Admin/Support/RegistrarPage.php': (0, 1),
    'Staff/Requests/StaffReviewHistory.php': (0, 1), 'Admin/Support/SupportDetails.php': (0, 1),
    'Catalogue/Staff/TldFacts.php': (0, 3),
    'Catalogue/Staff/TldTerms.php': (0, 2), 'Catalogue/OfferState.php': (0, 4),
    'Registrars/Contract/HistoryScan.php': (0, 1), 'Data/NameserverEvidence.php': (0, 1), 'Registrars/SendFailure.php': (0, 1),
    'Holding/Adoption/AdoptionMapping.php': (0, 1),
    'Holding/Observation/HoldingReadRetry.php': (0, 1), 'Holding/Observation/ObservationRecords.php': (0, 1),
    'Holding/Retention/EventRetention.php': (0, 1), 'Holding/Retention/HoldingDeparture.php': (0, 1),
    'Management/Records/OwnerRecords.php': (0, 1), 'Models/DnsTemplate.php': (0, 1),
    'Operations/Authority/AcquisitionRetryProof.php': (0, 1),
    'Operations/Reconciliation/AcquisitionRead.php': (0, 1), 'Registrars/Enom/Expiry.php': (0, 1),
    'Registrars/NameSilo/Driver.php': (0, 1),
    'Renewal/Execution/RenewalRepeatWait.php': (0, 1), 'Registrars/Accounts/BalanceForecast.php': (0, 1),
    'Storefront/Checkout/CartCheckoutRefresh.php': (0, 1),
    'Holding/Customer/NativePresenter.php': (0, 1), 'Storefront/Search/PublicRegistryReader.php': (0, 1), 'Storefront/Search/Rdap.php': (0, 2),
    'Renewal/Reminders/ReminderDelivery.php': (0, 1),
    'Staff/Holdings/DomainHistory.php': (0, 1), 'Support/DemoData.php': (0, 1),
    'Transfer/Execution/TransferPayments.php': (0, 1), 'Transfer/Input/TransferInputs.php': (0, 2),
}

# Broad catches in Registrars/ around a read, a query or a callback: how many, and why a database error may end there.
DATABASE = {
    'Accounts/AccountBindings.php': (5, 'Settings writes and credential checks: a failure rolls back, verifies nothing and changes no account. '
        'A paid command keeps its reply when the pause for its refused login is not saved; the next read saves it.'),
    'Accounts/BalanceReads.php': (1, 'An unsaved balance is logged and read again.'),
    'Accounts/LiveActivation.php': (1, 'Shows no saved choices; the grant itself rethrows.'),
    'Accounts/ProviderSendGuard.php': (1, 'A guard that fails refuses the send.'),
    'Accounts/RegistrarBalances.php': (4, 'The balance stays unread or its alert due, and both are retried.'),
    'Dispatch/RegistrarRegistry.php': (2, 'A credential check that fails is unconfirmed, never verified.'),
    'Enom/AccountVerifier.php': (1, 'As above.'),
    'NameSilo/CredentialAuthenticator.php': (1, 'As above.'),
    'Enom/Accounts/ApiCallLimits.php': (2, 'Unknown limits show as unknown; sends check their own.'),
    'Enom/Accounts/EnomBillZones.php': (1, 'An unsaved sample is logged and taken again.'),
    'Enom/Accounts/EnomLiveCalls.php': (1, 'Says that the limits could not be read; sends are refused.'),
    'Enom/Accounts/EnomTestSendLimit.php': (2, 'An unreadable count refuses the send.'),
    'Enom/Driver.php': (1, 'Keeps only a used-up budget; every subclass, so a database error, is thrown on.'),
    'Enom/EnomAdoptionReader.php': (1, 'An import check that fails imports nothing.'),
    'NameSilo/NameSiloAdoptionReader.php': (1, 'As above.'),
    'Enom/Management.php': (3, 'The family stays unread with its cause, or the sent change unconfirmed.'),
    'Enom/ObservationReader.php': (1, 'The family stays unread with its cause.'),
    'NameSilo/ObservationReader.php': (1, 'As above.'),
    'Enom/Registration.php': (2, 'The accepted purchase outlives every later step.'),
    'NameSilo/Registration.php': (1, 'As above.'),
    'NameSilo/DsRegistryPolicy.php': (1, 'Reviewed facts in memory: no query.'),
    'NameSilo/Api/CurlTransport.php': (1, 'A callback that fails means not sent.'),
}

STRING = r"""(?:'(?:\\.|[^'\\])*'|"(?:\\.|[^"\\])*")"""
MESSAGE = r'\$\w+->getMessage\s*\(\s*\)'
COMPARE = re.compile(rf'{MESSAGE}\s*(?:===|!==)\s*{STRING}|{STRING}\s*(?:===|!==)\s*{MESSAGE}')
LIST = re.compile(rf'\bin_array\s*\(\s*{MESSAGE}\s*,\s*\[')
MATCH = re.compile(rf'\bmatch\s*\(\s*{MESSAGE}\s*\)\s*\{{')
REF = r'(?P<owner>\w+)::(?P<constant>\w+)'
LOOKUP = re.compile(rf'{REF}(?:\s*\[[^\[\]]+\])*?\s*\[\s*{MESSAGE}\s*\]|'
                    rf'array_key_exists\s*\(\s*{MESSAGE}\s*,\s*(\w+)::(\w+)')
ARRAY = re.compile(r'\bconst\s+(\w+)\s*=\s*\[')
TOKEN = re.compile(rf'{STRING}|[{{}}\[\](),]')  # quoted brackets do not end an expression
KEY = re.compile(rf'{STRING}(?:\s*=>)?')
CATCH = re.compile(r'catch\s*\(\s*\\?Throwable(?:\s+\$\w+)?\s*\)\s*\{', re.S)
TRY = re.compile(r'\btry\s*\{')
HANDLER = re.compile(r'\s*catch\s*\(([^)]*)\)\s*\{')
BROAD = re.compile(r'\\(?:Throwable|Exception|RuntimeException)\b')  # PDOException extends RuntimeException
ONLY_RETHROWN = re.compile(r'\s*throw \$\w+;\s*\}')
RETHROWN = re.compile(r'\bthrow \$\w+;|requireReadSuccess\(')
NEGATED = re.compile(r'!\s*\(?\s*\$\w+\s+instanceof\s+\\?PDOException')
BRANCH = re.compile(r'\b(?:if|elseif|foreach|while|match|switch)\s*\(')
OUTSIDE = re.compile(r'(?:->|::)(?:read(?:Domain)?|get|request|exchange|send|observe|reconcile|discover|authenticate|verify|balance(?:Reader)?|count|usage|query|where(?:Key)?|find(?:OrFail)?|first|sole|exists|update|save)\('
                     r'|\b(?:DB|RateLimiter)::|\$\w+\(|\(\$[\w>-]+\)\(')
COMMENT = re.compile(rf'{STRING}|/\*.*?\*/|//[^\n]*', re.S)
EMPTY = re.compile(r"""^\s*(?:/\*.*?\*/\s*|//[^\n]*\n\s*)*return\s+(false|null|\[\]|0|''|""|0\.0)\s*;\s*(?:/\*.*?\*/\s*|//[^\n]*\n\s*)*\}""", re.S)


def items(source, start):
    """Split a bracketed expression into its top-level comma-separated items."""
    depth = 0
    for token in TOKEN.finditer(source, start):
        value = token[0]
        if value in ('{', '[', '('):
            depth += 1
        elif value in ('}', ']', ')'):
            if depth == 0:
                yield source[start:token.start()].strip()
                return
            depth -= 1
        elif value == ',' and depth == 0:
            yield source[start:token.start()].strip()
            start = token.end()


def code(source):
    """Blank PHP comments so a commented item still counts; quoted text stays as is."""
    return COMMENT.sub(lambda m: m[0] if m[0][0] in '\'"' else ' ', source)


def sentences(source, stem, refs):
    found = len(COMPARE.findall(source))
    found += sum(bool(re.fullmatch(STRING, part)) for m in LIST.finditer(source) for part in items(source, m.end()))
    found += sum(bool(re.match(rf'{STRING}\s*(?:=>|$)', part))
                 for m in MATCH.finditer(source) for part in items(source, m.end()))
    return found + sum(literal_keys(items(source, m.end())) for m in ARRAY.finditer(source) if (stem, m[1]) in refs)


def literal_keys(parts):
    return sum(key[0].endswith('=>') for part in parts for key in KEY.finditer(part))


def counts():
    sources = {str(p.relative_to(ROOT/'Domains')): code(p.read_text()) for p in (ROOT/'Domains').rglob('*.php')}
    refs = {('CartHandoffFailure', 'MESSAGES')}
    for path, source in sources.items():
        for owner, name, other, other_name in LOOKUP.findall(source):
            owner, name = owner or other, name or other_name
            refs.add((Path(path).stem if owner in ('self', 'static') else owner, name))
    found = {}
    for path, source in sources.items():
        matches = sentences(source, Path(path).stem, refs)
        silent = sum(bool(EMPTY.match(source[m.end():m.end()+400])) for m in CATCH.finditer(source))
        if matches or silent:
            found[path] = (matches, silent)
    return found


def block(source, start):
    """The end of the block whose opening brace is just before start."""
    depth = 1
    for token in TOKEN.finditer(source, start):
        depth += (token[0] == '{') - (token[0] == '}')
        if depth == 0:
            return token.end()
    raise ValueError('Unclosed block')


def rethrows(body):
    """Whether a handler passes a database error on: a throw outside every branch, or one in a branch that names it."""
    at = 0
    while throw := RETHROWN.search(body, at):
        branch = BRANCH.search(body, at, throw.start())
        if not branch:
            return True
        opened = body.find('{', branch.end(), throw.start())
        if opened >= 0 and 'PDOException' in NEGATED.sub('', body[branch.end():opened]):
            return True
        at = block(body, opened+1) if opened >= 0 else throw.end()
    return False


def swallowed(source):
    """Lines of broad catches around a read, a query or a callback that turn a database error into a registrar result."""
    for attempt in TRY.finditer(source):
        at = block(source, attempt.end())
        outside = OUTSIDE.search(source, attempt.end(), at)
        while handler := HANDLER.match(source, at):
            at = block(source, handler.end())
            body = source[handler.end():at]
            database = 'PDOException' in handler[1]
            if outside and (not ONLY_RETHROWN.fullmatch(body) if database else BROAD.search(handler[1]) and not rethrows(body)):
                yield source.count('\n', 0, handler.start(1))+1
            if database:
                break


class FailurePatterns(unittest.TestCase):
    def test_a_database_error_is_not_a_registrar_result(self):
        read = "try { $r = $this->read($q); } %s catch (\\Throwable $e) { %s }"
        for expected, handlers in ((1, ('', 'return null;')), (0, (r'catch (\PDOException $e) { throw $e; }', 'return null;')), (0, ('', 'log($e); throw $e;')),
                                   (1, ('', 'if ($e instanceof ReadRefusal) { throw $e; } return null;')), (0, ('', 'if ($e instanceof \\PDOException) { throw $e; } return null;')),
                                   (1, ('', 'if (!$e instanceof \\PDOException) { throw $e; } return null;')),
                                   (1, (r'catch (\PDOException $e) { return null; }', 'throw $e;'))):
            with self.subTest(handlers=handlers):
                self.assertEqual(expected, len(list(swallowed(read % handlers))))
        self.assertEqual([], list(swallowed('try { $d = json_decode($s); } catch (\\Throwable) { return null; }')))

    def test_registrar_catches_let_database_errors_through(self):
        root = ROOT/'Domains/Registrars'
        found = {str(p.relative_to(root)): lines for p in root.rglob('*.php') if (lines := list(swallowed(code(p.read_text()))))}
        over = [f'{p}: lines {lines}, limit {DATABASE.get(p, (0,))[0]}' for p, lines in sorted(found.items()) if len(lines) > DATABASE.get(p, (0,))[0]]
        self.assertEqual([], over, 'Rethrow \\PDOException before the broad catch, or add the file to DATABASE with its reason.\n'+'\n'.join(over))
        self.assertEqual({}, {p: n for p, (n, _) in DATABASE.items() if len(found.get(p, ())) < n}, 'Lower these DATABASE entries to the count found.')

    def test_commented_match_arm_counts(self):
        arm = "match ($error->getMessage()) { %s'New refusal.' => null, default => null };"
        for comment in ('', '/* refusal */ ', '// refusal\n'):
            with self.subTest(comment=comment):
                self.assertEqual(1, sentences(code(arm % comment), 'X', set()))
        self.assertEqual(1, sentences(code("match ($e->getMessage()) { 'See // and /* here.' => 1, default => 0 };"), 'X', set()))

    def test_failure_patterns_only_go_down(self):
        found = counts()
        for index, fix in enumerate((
                'Name the sentence as a constant on the class that raises it and match the constant, or branch on the exception type.',
                r'Catch the exception you expect (usually \Exception, or \DomainException for a refusal).')):
            with self.subTest(pattern=index):
                over = [f'{p}: {n[index]}, limit {BASELINE.get(p, (0, 0))[index]}'
                        for p, n in sorted(found.items()) if n[index] > BASELINE.get(p, (0, 0))[index]]
                self.assertEqual([], over, fix+'\nNever raise BASELINE; lower its entry when a count falls.\n'+'\n'.join(over))


if __name__ == '__main__':
    unittest.main()
