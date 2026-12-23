<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Customer;
use App\Models\Invoice;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Presentation\{RequestStatus, Tone};
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
/** What happened to a domain, for its owner's History: only events we hold, each with its own time. Changes to its settings keep their own rows (OwnedDomain::progress).
 * Each is event (its key), label, tone, date and the invoice it names as [name, url], or null. */
final class OwnerEvents
{
    /** The order, then the registration it became. */
    public static function order(?Operation $op, ?Invoice $invoice): array
    {
        return $op?->state === 'succeeded' ? self::event('acquired', $op->action === 'transfer' ? 'Domain transferred' : 'Domain registered', $op->completed_at, $invoice)
            : self::event('ordered', 'Order received', $op?->created_at);
    }
    /** A renewal from its invoice to the new expiry, or null while it reads as a change: on its way, held or ended. */
    public static function renewal(Operation $op, ?Invoice $invoice, DomainStateInputs $in): ?array
    {
        return match (RequestStatus::key(RequestStatus::readsAs($op->state, $op->safe_code))) {
            'awaiting_payment' => $invoice === null ? [] : [...self::event('payment', 'Payment submitted', $in->paymentSubmitted($invoice), tone: Tone::Progress), ...self::event('invoiced', 'Renewal invoice issued', $invoice->created_at, $invoice)],
            'completed' => self::event('renewed', 'Domain renewed', $op->completed_at, $invoice),
            default => null,
        };
    }
    /** The customer's own Auto-renew changes. */
    public static function autoRenew(Domain $d): array
    {
        $events = [];
        $changes = \Illuminate\Support\Facades\DB::table(Audit::TABLE)->where(['subject_type'=>'domain', 'subject_id'=>$d->id, 'kind'=>'owner_auto_renew',
            'owner_id'=>$d->user_id, 'actor_id'=>$d->user_id])->orderByDesc('id')->limit(20)->get();
        foreach ($changes as $row) {
            $on = rescue(static fn () => Audit::details($row)['data']['enabled'], report: false);
            if ($on !== null) { array_push($events, ...self::event($on ? 'auto_renew_on' : 'auto_renew_off', 'Auto-renew turned '.($on ? 'on' : 'off'), \Carbon\CarbonImmutable::parse($row->occurred_at, 'UTC'))); }
        }
        return $events;
    }
    public static function link(?Invoice $invoice): ?array
    { return $invoice === null ? null : [$invoice->number ?: 'Proforma #'.$invoice->id, route('invoices.show', $invoice)]; }
    private static function event(string $event, string $label, ?\Carbon\CarbonInterface $at, ?Invoice $invoice = null, Tone $tone = Tone::Ok): array
    { return $at === null ? [] : [['event' => $event, 'label' => $label, 'tone' => $tone->value, 'date' => $at->toIso8601String(), 'invoice' => self::link($invoice)]]; }
}
