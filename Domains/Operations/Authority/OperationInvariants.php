<?php
// Adapted from Enom d2c55e2 Models/Operation.php; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Authority;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalReplacements;

use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{CheckoutEvidence, ContactSetup};
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementEvidence;
use Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\{CapturedChargeReview, RegistrarAnswers};
use Paymenter\Extensions\Servers\Domains\Operations\Work\BalanceRetries;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\OwnerSetup;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferRejections;

/**
 * What every operation write keeps true: bindings and original terms never change, evidence is only added, and each
 * feature's inputs change only through that feature's writer. Operations runs these on the filled model before it saves.
 */
final class OperationInvariants
{
    private const BINDING = ['id', 'domain_id', 'service_id', 'server_id', 'registrar_key', 'account_fingerprint', 'authority_generation', 'action',
        'term', 'invoice_id', 'invoice_item_id', 'operation_key', 'funding_basis', 'authorized_by', 'funding_reason'];
    /** Checkout evidence present once is never changed or removed. */
    private const FROZEN_POLICY = ['native_acquisition_cancelled_at', 'native_acquisition_closure', 'unpaid_retirement', 'price',
        'seller_revision', 'calendar', 'renewal', 'renewal_auto_pay', 'complimentary', 'management', InvoiceMoney::CLOSED_LINE_ENTITLEMENT];
    /** Append-only lists and their bounds. */
    private const HISTORY = ['staff_actions' => 100, 'renewal_resumptions' => 20];

    /** A new row: only the profile writer and the schedule writer set their columns, and features record their own evidence. */
    public static function issue(Operation $op): void
    {
        $attributes = $op->getAttributes();
        // A new row may carry empty copies (replicate); only the profile writer sets a value.
        if (($attributes['profile_fingerprint'] ?? null) !== null) { throw new \DomainException('Profile operation authority required.'); }
        foreach (Operation::SCHEDULE_FIELDS as $c) {
            if (($attributes[$c] ?? null) !== null) { throw new \DomainException('Operation schedule authority required.'); }
        }
        RegistrarAnswers::guard($op);
        CapturedChargeReview::guard($op);
        CheckoutEvidence::guardFormat($op->policy ?? []);
    }

    /** A filled update of a stored row, before it saves. */
    public static function update(Operation $op): void
    {
        if ($op->isDirty('profile_fingerprint')) { throw new \DomainException('Profile operation authority required.'); }
        if ($op->isDirty(Operation::SCHEDULE_FIELDS)) { throw new \DomainException('Operation schedule authority required.'); }
        CapturedChargeReview::guard($op);
        // The sealed attempt row freezes the desired state it was sealed against.
        if ($op->action === 'renew' && $op->isDirty('payload') && OperationAttempts::sealed((int) $op->id, StepKey::renew()) !== null) {
            throw new \DomainException('Sealed desired state is frozen.');
        }
        if ($op->isDirty(self::BINDING)) { throw new \DomainException('Operation binding and action are immutable.'); }
        RegistrarAnswers::guard($op);
        self::terms($op);
        ContactSetup::guardSnapshot($op);
        TransferInputs::guard($op);
        OwnerSetup::guard($op);
        ManagementEvidence::guard($op);
    }

    /** After the writer added its own history rows: retained history, attempt and money evidence. */
    public static function evidence(Operation $op): void
    {
        $before = $op->getOriginal('policy') ?? []; $after = $op->policy ?? [];
        foreach (self::HISTORY as $key => $limit) {
            if (!self::appended($before[$key] ?? [], $after[$key] ?? [], $limit)) { throw new \DomainException('Staff review history is append-only and bounded.'); }
        }
        if (!RenewalReplacements::retained($before, $after)) {
            throw new \DomainException('Renewal replacement review is retained.');
        }
        if (!self::appended($before['reconciliation_resumptions'] ?? [], $after['reconciliation_resumptions'] ?? [], 20)) {
            throw new \DomainException('Reconciliation resumptions are append-only.');
        }
        BalanceRetries::guard($op);
        if ($op->isDirty(['provider_order_id', 'confirmed_expires_at', 'completed_at']) && $op->acquisitionAttempt()?->reconciliation() !== null) {
            throw new \DomainException('Completion evidence is frozen.');
        }
        // The return destination is set once; only 'late' gives way to the first return's destination.
        $before = $op->getOriginal('return_to'); $after = $op->return_to;
        if ($after !== $before && ($before !== null && $before !== 'late' || !in_array($after, Operation::RETURN_TO, true))) {
            throw new \DomainException('The return destination is write-once.');
        }
        if ($op->getOriginal('waiver_note_id') !== null && $op->isDirty('waiver_note_id')) { throw new \DomainException('Claim funding evidence is frozen.'); }
    }

    private static function terms(Operation $op): void
    {
        $old = $op->getOriginal('policy') ?? []; $new = $op->policy ?? [];
        CheckoutEvidence::guardUpdate($old, $new);
        if (($old['account_complimentary'] ?? null) !== ($new['account_complimentary'] ?? null)) { throw new \DomainException('Complimentary grant is frozen.'); }
        if (isset($old['renewal']) && $op->isDirty(['base_expires_at', 'expected_expires_at'])) {
            throw new \DomainException('Issued renewal expiry obligations are frozen.');
        }
        foreach (self::FROZEN_POLICY as $key) {
            if (array_key_exists($key, $old) && (($new[$key] ?? null) !== $old[$key] || ($key === 'renewal_auto_pay' && !array_key_exists($key, $new)))) {
                throw new \DomainException('Checkout evidence is frozen.');
            }
        }
        $old = $op->getOriginal('cost') ?? []; $new = $op->cost ?? [];
        foreach (['estimated', 'currency', 'unit', 'actual'] as $key) {
            if (array_key_exists($key, $old) && ($new[$key] ?? null) !== $old[$key]
                && !($key === 'actual' && TransferRejections::correctsFee($op, $old[$key], $new[$key] ?? null))) {
                throw new \DomainException('Estimated cost evidence is frozen.');
            }
        }
    }

    /** $next keeps every entry of $history in order and adds at most up to $limit entries. */
    private static function appended(mixed $history, mixed $next, ?int $limit = null): bool
    {
        return is_array($history) && is_array($next) && array_is_list($next) && ($limit === null || count($next) <= $limit)
            && count($next) >= count($history) && array_slice($next, 0, count($history)) === $history;
    }
}
