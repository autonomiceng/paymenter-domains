<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Work;
use Paymenter\Extensions\Servers\Domains\Renewal\{Execution\RenewalRefused, PaymentClearanceFailure};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomSendRefused;
use Paymenter\Extensions\Servers\Domains\Operations\WriteHeld;
/** Closed vocabulary only: never derive a diagnostic from an exception message. */
enum RuntimeReason: string
{
    case ProcessingOff = 'processing_off';
    case SalesOff = 'sales_off';
    case SpendingPaused = 'automatic_spend_paused';
    case BillingOff = 'billing_off';
    case MissingAnchor = 'missing_anchor';
    case OfflineProvenance = 'offline_provenance';
    case NoInvoiceAuthority = 'no_invoice_authority';
    case OutsideCalendar = 'outside_billing_calendar';
    case LifecycleNotReady = 'lifecycle_not_ready';
    case DatabaseFailed = 'database_failure';
    case NativeRecordMissing = 'native_record_missing';
    case GuardRefused = 'guard_refused';
    case InvalidInput = 'invalid_input';
    case InvariantFailed = 'invariant_failed';
    case ProducerFailed = 'producer_failed';
    /** Existing write holds and renewal enums also have closed, constructor-validated vocabularies. */
    public static function failure(\Throwable $e): string
    {
        return match(true){
            PaymentClearanceFailure::needsRepair($e)=>'ae_stripe_repair_required',
            $e instanceof EnomSendRefused=>'enom_test_call_cap',
            $e instanceof WriteHeld=>$e->reason,
            $e instanceof RenewalRefused=>$e->reason->value,
            $e instanceof \Illuminate\Database\QueryException,$e instanceof \PDOException=>self::DatabaseFailed->value,
            $e instanceof \Illuminate\Database\Eloquent\ModelNotFoundException=>self::NativeRecordMissing->value,
            $e instanceof \DomainException=>self::GuardRefused->value,
            $e instanceof \InvalidArgumentException=>self::InvalidInput->value,
            $e instanceof \LogicException=>self::InvariantFailed->value,
            default=>self::ProducerFailed->value,
        };
    }
}
