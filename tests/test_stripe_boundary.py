# MIT, Copyright (c) 2026 Autonomic Engineering.
"""Only the money adapter may know or call the configured Stripe receipt owner."""
import re
import tempfile
import unittest
from pathlib import Path

from test_registrar_api_imports import BASE, BLADE_PHP, NOISE, ROOT, names

ADAPTER = 'Money/StripeGateway.php'
METHODS = ('autoPayDefault', 'savedCards', 'withReceiptScope', 'allocateReceiptReturn',
           'receiptReturnStatus', 'receiptLedger', 'receiptLedgerProjection', 'receiptReversals',
           'receiptPostingFacts', 'receiptPostingFactsFor', 'receiptLedgerProjectionFor',
           'receiptReversalProjection', 'lostDisputes', 'accountDisputes', 'accountDisputesFor', 'cancelInvoicePayments', 'invoicePaymentOpen',
           'chargeDomainsRenewal', 'autoPayGeneration', 'autoPayCoversInvoice', 'autoPayTiming', 'autoPayFirstCharge', 'autoPayRetryAt')
METHOD = '|'.join(METHODS)
OWNER = re.compile(r'\bAeStripe\b', re.I)
CALL = re.compile(r'(?:->|::)\s*(?:' + METHOD + r'|hasFunction)\b', re.I)
METHOD_STRING = re.compile(r'(?<![\\\w])(?:' + METHOD + r'|hasFunction)\b', re.I)
GENERIC_CHARGE = re.compile(r'\bExtensionHelper\s*::\s*charge\b', re.I)
GATEWAY = re.compile(r'\bgetExtension\s*\(\s*(?:([\'"])gateway\1|(?:[^()]|\([^()]*\))*?\btype\s*:\s*([\'"])gateway\2)', re.I)
# A hosting server's own buttons are not the gateway.
SERVER_ACTIONS = re.compile(r'\bExtensionHelper::hasFunction\(\$[\w>-]+->server,\s*\'getActions\'\)')
DYNAMIC = re.compile(r'(?:->|::)\s*(?:\$|\{)|\b(?:call_user_func(?:_array)?|forward_static_call(?:_array)?)\s*\(|::\s*call\s*\(', re.I)


def violations(source, adapter=False, blade=False):
    source = SERVER_ACTIONS.sub('true', source)
    strings = [m[0] for m in NOISE.finditer(source)
               if m[0].startswith(("'", '"', '<<<'))]
    code = NOISE.sub("''", source)
    blocks = ''.join((m[1] if m[1] is not None else m[2])+';\n'
                     for m in BLADE_PHP.finditer(source)) if blade else ''
    imported = names('<?php\n'+blocks if blade else source)
    if adapter:
        problems = []
        if any(n == BASE[:-1] or n.startswith(BASE) for n in imported):
            problems.append('Domains dependency')
        if DYNAMIC.search(code):
            problems.append('dynamic dispatch')
        if GENERIC_CHARGE.search(code) or re.search(r'->\s*charge\b', code, re.I):
            problems.append('gateway method')
        return problems
    problems = []
    if OWNER.search(code) or any(OWNER.search(n) for n in [*strings, *imported]):
        problems.append('gateway identity')
    if CALL.search(code) or GENERIC_CHARGE.search(code) or any(METHOD_STRING.search(s) for s in strings):
        problems.append('gateway method')
    if GATEWAY.search(source) and re.search(r'\bgetExtension\s*\(', code):
        problems.append('gateway resolution')
    return problems


def scan(root):
    return {str(path.relative_to(root)): found for path in sorted(root.rglob('*.php'))
            if (found := violations(path.read_text(), str(path.relative_to(root)) == ADAPTER,
                                    path.name.endswith('.blade.php')))}


class StripeBoundary(unittest.TestCase):
    def test_runtime(self):
        self.assertEqual({}, scan(ROOT/'Domains'))

    def test_rejected_forms(self):
        fixtures = [
            ("use Paymenter\\Extensions\\Gateways\\{AeStripe as Card};", False, 'gateway identity'),
            ("$gateway = \\Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe::class;", False, 'gateway identity'),
            ("$row = 'AeStripe';", False, 'gateway identity'),
            ("$owner->receiptLedger($invoice);", False, 'gateway method'),
            ("$method = 'receiptReversalProjection';", False, 'gateway method'),
            ("ExtensionHelper::charge($gateway, $invoice, $agreement);", False, 'gateway method'),
            ("$owner->autoPayGeneration($user);", False, 'gateway method'),
            ("ExtensionHelper::hasFunction($row, 'anything');", False, 'gateway method'),
            ("ExtensionHelper::getExtension('gateway', $row->extension);", False, 'gateway resolution'),
            ("ExtensionHelper::getExtension(type: 'gateway', extension: $row->extension);", False, 'gateway resolution'),
            ("ExtensionHelper::getExtension(extension: $row->extension, type: 'gateway');", False, 'gateway resolution'),
            ("$owner->$method($invoice);", True, 'dynamic dispatch'),
            ("$owner->{$method}($invoice);", True, 'dynamic dispatch'),
            ("ExtensionHelper::call($row, $method, []);", True, 'dynamic dispatch'),
            ("call_user_func([$owner, $method]);", True, 'dynamic dispatch'),
            (f"use {BASE}Models\\{{Operation as Op}};", True, 'Domains dependency'),
            (f"use {BASE}Money\\Returns\\ReceiptReturns;", True, 'Domains dependency'),
        ]
        for source, adapter, expected in fixtures:
            with self.subTest(source=source):
                self.assertIn(expected, violations('<?php\n'+source, adapter))

    def test_nested_blade_and_class_name(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            path = root/'views/nested/probe.blade.php'
            path.parent.mkdir(parents=True)
            path.write_text("@php($owner->receiptLedger($invoice))")
            self.assertEqual({'views/nested/probe.blade.php': ['gateway method']}, scan(root))
        self.assertEqual([], violations(f'<?php\nuse {BASE}Money\\Returns\\ReceiptReversals; ReceiptReversals::forInvoice($invoice);'))
        self.assertEqual([], violations('<?php // AeStripe and receiptLedger\nclass Native {}'))
        self.assertEqual([], violations("<?php\nExtensionHelper::getExtension(extension: $row->extension, type: 'server');"))
        self.assertEqual([], violations("<?php\nExtensionHelper::getExtension('server', $row->extension, ['label' => 'gateway']);"))
        self.assertEqual([], violations(f'''<?php $class = '{BASE}Money\\Returns\\ReceiptReversals';'''))


if __name__ == '__main__':
    unittest.main()
