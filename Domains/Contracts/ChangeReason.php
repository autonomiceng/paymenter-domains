<?php
// MIT. See LICENSE.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Contracts;

use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementStopped;

/** Stable codes for hosts. An unknown provider outcome is never an invitation to submit again. */
enum ChangeReason: string
{
    case NotOwner = 'not_owner';
    case Permission = 'permission_required';
    case InvalidReference = 'invalid_reference';
    case ReferenceConflict = 'reference_conflict';
    case NoRequest = 'no_request';
    case OutcomeUnavailable = 'outcome_unavailable';
    case InvalidPreview = 'invalid_preview';
    case TargetChanged = 'target_changed';
    case InvalidNameservers = 'invalid_nameservers';
    case NameserversDs = 'nameservers_ds';
    case NameserversGlue = 'nameservers_glue';
    case InvalidRecord = 'invalid_record';
    case AmbiguousRecord = 'ambiguous_record';
    case RecordChanged = 'record_changed';
    case RecordsChanged = 'records_changed';
    case RecordsUnavailable = 'records_unavailable';
    case DelegationChanged = 'delegation_changed';
    case OtherSteps = 'other_steps_required';
    case EarlierRequest = 'earlier_request';
    case ReadUnavailable = 'read_unavailable';
    case ManagementUnavailable = 'management_unavailable';
    case InvalidChoice = 'invalid_choice';
    case InvalidTerm = 'invalid_term';
    case PriceChanged = 'price_changed';
    case AlreadySet = 'already_set';
    case BillingChanged = 'billing_changed';
    case BillingBusy = 'billing_busy';
    case RenewalUnavailable = 'renewal_unavailable';
    case InvoiceReview = 'invoice_review';
    case PaymentOpen = 'payment_open';
    case PaymentUnavailable = 'payment_unavailable';
    case ProviderRefused = 'management_provider_refused';
    case Retired = 'management_retired';
    case PreparationFailed = 'management_preparation_failed';
    case DefinitelyUnsent = 'management_definitely_unsent';
    case TestLimit = 'enom_test_management_call_cap';

    public function next(): string
    {
        return match ($this) {
            self::NotOwner, self::Permission => 'denied',
            self::AlreadySet => 'no_change',
            self::InvalidNameservers, self::InvalidTerm, self::InvalidChoice, self::InvalidReference, self::InvalidRecord => 'correct_input',
            self::ReferenceConflict => 'investigate',
            self::NoRequest, self::OutcomeUnavailable => 'check_status',
            self::PriceChanged, self::BillingChanged, self::InvalidPreview, self::TargetChanged, self::RecordChanged, self::RecordsChanged, self::DelegationChanged => 'preview_again',
            self::BillingBusy, self::EarlierRequest, self::ReadUnavailable => 'wait',
            self::RenewalUnavailable, self::InvoiceReview, self::PaymentOpen, self::PaymentUnavailable,
            self::Retired, self::PreparationFailed, self::DefinitelyUnsent, self::TestLimit,
            self::NameserversDs, self::NameserversGlue, self::AmbiguousRecord, self::RecordsUnavailable, self::OtherSteps, self::ManagementUnavailable, self::ProviderRefused => 'domain_page',
        };
    }

    public function stop(): never { throw new ManagementStopped($this->value); }
}
