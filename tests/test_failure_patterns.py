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
    'Admin/Pages/RegistrarSetup.php': (0, 1), 'Admin/Pages/WhatYouSell.php': (1, 1),
    'Admin/Resources/DomainResource/Pages/AdoptDomain.php': (0, 1),
    'Admin/Resources/DomainResource/Pages/ViewDomain.php': (0, 2),
    'Admin/Resources/OperationResource.php': (0, 1),
    'Admin/Resources/OperationResource/Pages/ViewOperation.php': (0, 1),
    'Admin/Resources/TldResource/Pages/Concerns/TldSalesPage.php': (0, 1),
    'Admin/Resources/TldResource/Pages/SetUpSales.php': (2, 0),
    'Admin/Support/AccountChecklist.php': (0, 1),
    'Admin/Support/AccountMoneyHoldActions.php': (0, 1),
    'Admin/Support/AcquisitionActions.php': (14, 1),
    'Admin/Support/AcquisitionPaymentReview.php': (0, 1),
    'Admin/Support/DefaultNameservers.php': (0, 1), 'Admin/Support/DemoTag.php': (0, 1),
    'Admin/Support/DepartedHistory.php': (0, 1), 'Admin/Support/DepartedPage.php': (0, 1),
    'Admin/Support/DepartureConfirm.php': (8, 2),
    'Admin/Support/DnsTemplateActions.php': (3, 0),
    'Admin/Support/DomainEditActions.php': (8, 0), 'Admin/Support/Facts.php': (0, 1),
    'Admin/Support/HistoryRecovery.php': (0, 1),
    'Admin/Support/HoldingActions.php': (10, 1), 'Admin/Support/Labels.php': (0, 1),
    'Admin/Support/LiveActivationAction.php': (0, 1),
    'Admin/Support/ManagementCheck.php': (0, 1),
    'Admin/Support/OperationActions.php': (0, 4),
    'Admin/Support/RegistrarFacts.php': (0, 3), 'Admin/Support/RegistrarPage.php': (0, 1),
    'Admin/Support/RequestFacts.php': (14, 6),
    'Admin/Support/SettingsActions.php': (51, 5),
    'Admin/Support/StaffReviewHistory.php': (0, 1),
    'Admin/Support/SupportDetails.php': (0, 1), 'Admin/Support/TldFacts.php': (0, 3),
    'Admin/Support/TldRegistrar.php': (11, 2), 'Admin/Support/TldTerms.php': (0, 2),
    'Catalogue/Feed/OfferPorts.php': (0, 1),
    'Catalogue/OfferState.php': (0, 4),
    'Catalogue/Staff/SettingsCatalogue.php': (0, 2),
    'Data/Adoption/Review.php': (18, 0),
    'Data/BalanceRetry.php': (0, 1), 'Data/HistoryScan.php': (0, 1),
    'Data/NameserverEvidence.php': (0, 1), 'Data/SendFailure.php': (0, 1),
    'Holding/Adoption/AdoptionMapping.php': (0, 1),
    'Holding/Observation/ObservationRecords.php': (0, 1),
    'Holding/Retention/EventRetention.php': (0, 1),
    'Http/Controllers/OwnerRenewalController.php': (4, 0),
    'Management/Changes/CorrectionProgress.php': (0, 1),
    'Management/Changes/ManagementCorrections.php': (0, 1),
    'Management/Changes/ManagementProgress.php': (0, 1),
    'Management/Changes/ManagementRequests.php': (0, 1),
    'Management/Changes/ManagementSequence.php': (0, 1),
    'Management/Records/OwnerRecords.php': (0, 1),
    'Models/DnsTemplate.php': (0, 1),
    'Money/Returns/CreditsRejectedRequests.php': (4, 0),
    'Money/Returns/ReceiptReturns.php': (0, 1), 'Money/Returns/RefundPayment.php': (0, 1),
    'Money/StripeGateway.php': (0, 1),
    'Operations/Authority/AcquisitionRetryProof.php': (0, 4),
    'Operations/Reconciliation/AcquisitionRead.php': (0, 1),
    'Registrars/Dispatch/Accounts.php': (0, 1),
    'Registrars/Enom/Driver.php': (3, 0), 'Registrars/Enom/Expiry.php': (0, 1),
    'Registrars/NameSilo/ActivationEvidence.php': (0, 1),
    'Registrars/NameSilo/Driver.php': (0, 1),
    'Registrars/NameSilo/DsRegistryPolicy.php': (0, 1),
    'Registrars/NameSilo/LiveRuntime.php': (0, 3),
    'Registrars/NameSilo/Registration.php': (0, 1),
    'Registrars/NameSilo/TestCatalogueFacts.php': (0, 1),
    'Registrars/NameSilo/TestRuntime.php': (0, 3),
    'Registration/Checkout/NewAccountLimits.php': (0, 2),
    'Renewal/Cycle/AutoPayAuthorization.php': (0, 1),
    'Renewal/Execution/RenewalCompletion.php': (0, 1),
    'Renewal/Execution/RenewalRepeatWait.php': (0, 1),
    'Renewal/Reminders/NoticeReviews.php': (0, 1),
    'Services/AcquisitionRetirement.php': (0, 2), 'Services/AcquisitionSetup.php': (0, 1),
    'Services/ApiCallLimits.php': (0, 1), 'Services/BalanceForecast.php': (0, 1),
    'Services/CapturedChargeReview.php': (0, 2),
    'Services/CartCheckoutRefresh.php': (0, 1),
    'Services/CartHandoffFailure.php': (63, 0),
    'Services/CheckoutEligibility.php': (1, 0), 'Services/ComplimentaryCosts.php': (0, 1),
    'Services/ComplimentaryInvoices.php': (0, 1),
    'Services/ContactStepRetries.php': (0, 1), 'Services/DepartureProof.php': (0, 1),
    'Services/EnomBillZones.php': (0, 1), 'Services/EnomLateRenewal.php': (0, 2),
    'Services/EnomLive.php': (0, 1), 'Services/EnomTestManagement.php': (0, 1),
    'Services/EnomTestRegistration.php': (0, 2), 'Services/EnomTestSendLimit.php': (0, 1),
    'Services/EnomTestTransfer.php': (0, 1), 'Services/HoldingDeparture.php': (1, 1),
    'Services/HoldingObservationWork.php': (0, 1),
    'Services/HoldingReadRetry.php': (0, 1), 'Services/LiveActivation.php': (0, 2),
    'Services/ManagementEvidence.php': (0, 1),
    'Services/NameSiloFeatureSettings.php': (0, 1),
    'Services/NameSiloSandbox.php': (0, 1), 'Services/NativePresenter.php': (0, 2),
    'Services/ObligationAlerts.php': (0, 3), 'Services/OwnedDomains.php': (0, 2),
    'Services/PriceHoldRetries.php': (0, 1), 'Services/PrivacyRetirement.php': (0, 1),
    'Services/ProfileContactOperations.php': (2, 0),
    'Services/PublicRegistryReader.php': (0, 1), 'Services/Rdap.php': (0, 2),
    'Services/ReadFailure.php': (26, 0), 'Services/RegistrarAnswers.php': (0, 1),
    'Services/RegistrarCheck.php': (0, 1), 'Services/RegistrationProfiles.php': (0, 1),
    'Services/ReminderDelivery.php': (0, 1), 'Services/RenewalAuthority.php': (0, 2),
    'Services/RenewalAutoPay.php': (0, 1), 'Services/RenewalCycles.php': (0, 2),
    'Services/RenewalReplacements.php': (0, 2), 'Services/Runtime.php': (0, 1),
    'Services/RuntimePorts.php': (0, 2), 'Services/RuntimeWork.php': (0, 1),
    'Services/StaffOperationWrites.php': (0, 2), 'Services/Storefront.php': (1, 0),
    'Services/TransferInputs.php': (0, 2), 'Services/TransferPayments.php': (0, 1),
    'Staff/Holdings/DomainDecisions.php': (0, 1),
    'Staff/Holdings/DomainHistory.php': (0, 1),
    'Staff/Release/HeldRelease.php': (0, 1),
    'Support/DemoData.php': (0, 1),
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


def literal_keys(parts):
    return sum(key[0].endswith('=>') for part in parts for key in KEY.finditer(part))


def counts():
    sources = {str(p.relative_to(ROOT/'Domains')): p.read_text() for p in (ROOT/'Domains').rglob('*.php')}
    refs = {('CartHandoffFailure', 'MESSAGES')}
    for path, source in sources.items():
        for owner, name, other, other_name in LOOKUP.findall(source):
            owner, name = owner or other, name or other_name
            refs.add((Path(path).stem if owner in ('self', 'static') else owner, name))
    found = {}
    for path, source in sources.items():
        sentences = len(COMPARE.findall(source))
        sentences += sum(bool(re.fullmatch(STRING, part)) for m in LIST.finditer(source) for part in items(source, m.end()))
        sentences += sum(bool(re.match(rf'{STRING}\s*(?:=>|$)', part))
                         for m in MATCH.finditer(source) for part in items(source, m.end()))
        sentences += sum(literal_keys(items(source, m.end())) for m in ARRAY.finditer(source)
                         if (Path(path).stem, m[1]) in refs)
        silent = sum(bool(EMPTY.match(source[m.end():m.end()+400])) for m in CATCH.finditer(source))
        if sentences or silent:
            found[path] = (sentences, silent)
    return found


class FailurePatterns(unittest.TestCase):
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
