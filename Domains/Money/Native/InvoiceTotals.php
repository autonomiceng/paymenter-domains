<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money\Native;

use App\Admin\Resources\AdjustmentNoteResource\Pages\{CreateAdjustmentNote, EditAdjustmentNote, ListAdjustmentNotes};
use App\Admin\Resources\InvoiceResource\Pages\{EditInvoice, ListInvoices, ViewInvoice};
use App\Admin\Resources\InvoiceResource\RelationManagers\{AdjustmentNotesRelationManager, TransactionsRelationManager};
use App\Enums\AdjustmentNoteStatus;
use App\Models\{AdjustmentNote, Invoice, InvoiceItem, InvoiceTransaction, Service};
use Filament\Actions\{Action, DeleteBulkAction};
use Filament\Actions\Events\ActionCalling;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\{DB, Event};
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Money\Returns\{RefundPayment, RefundProof};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Money\Allocations\FundsWaits;
use Paymenter\Extensions\Servers\Domains\Presentation\RequestStatus;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt;

final class InvoiceTotals
{
    public static function boot(): void
    {
        Action::configureUsing(static function (Action $action): void {
            if ($action->getName()==='cancel') { $action->databaseTransaction(fn()=>self::cancelAction($action)); }
            if ($action->getName()==='refund') {
                // Refuse before validation and before other extensions' ActionCalling listeners.
                $action->beforeFormValidated(static function () use ($action): void {
                    if ($action->getLivewire() instanceof TransactionsRelationManager
                        && ($payment=$action->getRecord()) instanceof InvoiceTransaction && Operation::where('invoice_id',$payment->invoice_id)->exists()) {
                        self::refuse('No refund was sent or recorded. Return domain payments from the request on the Domains page. For other charges, or if the request has no refund action, ask billing to review the invoice.');
                    }
                });
            }
            if (in_array($action->getName(),['delete','deleteBulk','void'],true)) {
                $action->databaseTransaction(fn()=>($page=$action->getLivewire()) instanceof AdjustmentNotesRelationManager || $page instanceof EditAdjustmentNote || $page instanceof ListAdjustmentNotes);
            }
        });
        $pageTransaction=fn()=>($page=\Livewire\Livewire::current()) instanceof EditInvoice || $page instanceof CreateAdjustmentNote || $page instanceof EditAdjustmentNote;
        // Other payment extensions may configure EditInvoice during boot; retain the note-page scope at panel boot.
        \Filament\Facades\Filament::getPanel('admin')?->databaseTransactions($pageTransaction)->bootUsing(fn($panel)=>$panel->databaseTransactions($pageTransaction));
        Event::listen(ActionCalling::class,static function (Action $action): void {
            if ($action instanceof DeleteBulkAction && (($page=$action->getLivewire()) instanceof ListAdjustmentNotes || $page instanceof AdjustmentNotesRelationManager)
                && Operation::whereIn('invoice_id',$action->getSelectedRecordsQuery()->reorder()->select('invoice_id'))->exists()) {
                self::refuse('The selection includes adjustment notes on a domain invoice. Open each note separately on the Adjustment Notes page to review or void it.');
            }
            if (self::cancelAction($action) && !auth()->user()?->hasPermission('admin.invoices.update')) {
                self::refuse('You cannot cancel this invoice. Ask billing staff to cancel it.');
            }
        });
        foreach ([AdjustmentNote::class, InvoiceItem::class] as $model) {
            $model::saving(fn($row)=>self::guard($row,false));
            $model::deleting(fn($row)=>self::guard($row,true));
        }
    }

    private static function cancelAction(Action $action): bool
    {
        return $action->getName()==='cancel' && (($page=$action->getLivewire()) instanceof ViewInvoice || $page instanceof EditInvoice || $page instanceof ListInvoices)
            && ($invoice=$action->getRecord()) instanceof Invoice && Operation::where('invoice_id',$invoice->id)->exists();
    }

    public static function inTransaction(): bool
    { return DB::transactionLevel()>0 && DB::connection()->getPdo()->inTransaction(); }

    public static function lock(Invoice $invoice): Invoice
    {
        foreach (['items','adjustmentNotes'] as $relation) {
            $invoice->setRelation($relation,$invoice->{$relation}()->orderBy('id')->lockForUpdate()->get());
        }
        return $invoice;
    }

    private static function guard(AdjustmentNote|InvoiceItem $row,bool $delete): void
    {
        if (!Operation::whereIn('invoice_id',[$row->invoice_id,$row->getRawOriginal('invoice_id')])->exists()) { return; }
        if (!self::inTransaction()) { self::refuse('This invoice change must be saved together with its total. Open the invoice in the panel; correct issued charges with an adjustment note.'); }
        if ($row->exists && $row->isDirty(['id','invoice_id'])) { self::refuse('Issued invoice entries cannot be moved. Correct the invoice with an adjustment note instead.'); }
        $invoice=self::lock(Invoice::whereKey($row->invoice_id)->lockForUpdate()->firstOrFail());
        $relation=$row instanceof AdjustmentNote?'adjustmentNotes':'items';
        $previous=$invoice->{$relation}->firstWhere('id',$row->getRawOriginal('id'));
        if ($row->exists && !$previous) { self::refuse('This invoice entry changed. Refresh the invoice before retrying.'); }
        if ($row instanceof AdjustmentNote && $previous
            && Operation::where('invoice_id',$invoice->id)->orderBy('id')->lockForUpdate()->get(['id','waiver_note_id'])->contains('waiver_note_id',(int)$previous->id)) {
            self::refuse('This credit note closed a domain charge. Keep it and review the request on the Domains page.');
        }
        if ($row instanceof AdjustmentNote && !$row->exists && $row->status===null) { $row->status=AdjustmentNoteStatus::Active; }
        if ($row instanceof InvoiceItem && !$row->exists && $row->quantity===null) { $row->quantity=1; }
        $rows=$invoice->{$relation}->reject(fn($entry)=>$previous && $entry->id===$previous->id);
        if (!$delete) {
            $next=(new ($row::class))->setRawAttributes($previous?array_replace($previous->getAttributes(),$row->getDirty()):$row->getAttributes());
            if ($next instanceof InvoiceItem && (!is_numeric($next->quantity) || (int)$next->quantity!=$next->quantity)) {
                self::refuse('Invoice quantity must be a whole number. Correct the line quantity before saving.');
            }
            if ($next instanceof AdjustmentNote && $next->status===AdjustmentNoteStatus::Active && $row->isDirty(['type','amount','status'])
                && self::notePage() && ($refusal=self::noteRefusal($invoice))!==null) { self::refuse($refusal); }
            $rows->push($next);
        }
        $invoice->setRelation($relation,$rows);
        self::requireTotal($invoice);
        $row->setRelation('invoice',$invoice);
    }

    /** Why staff can add no credit or debit note to this invoice now, or null. A renewal is sent only for the exact amount it was
     * issued at, so a note waits until every domain request on the invoice has finished. A host hides its note button by this. */
    public static function noteRefusal(Invoice $invoice): ?string
    {
        return $invoice->status!=='cancelled' && Operation::where('invoice_id',$invoice->id)->whereNotIn('state',RequestStatus::FINISHED)->exists()
            ? 'No credit or debit note can be added while a domain request on this invoice is open. To give a discount, add account credit. For new charges, issue a new invoice.' : null;
    }

    /** Where staff write notes. Notes the system writes for a refund, plan change or closed domain line come from elsewhere. */
    private static function notePage(): bool
    {
        return ($page=\Livewire\Livewire::current()) instanceof EditInvoice || $page instanceof ViewInvoice || $page instanceof AdjustmentNotesRelationManager
            || $page instanceof CreateAdjustmentNote || $page instanceof EditAdjustmentNote || $page instanceof ListAdjustmentNotes;
    }

    /** A proved unsent renewal owns its entire dedicated invoice, never a kept peer's charge. */
    public static function returningRenewal(Invoice $invoice): bool
    {
        if ($invoice->items->count()!==1) { return false; }
        $closed=Operation::where('invoice_id',$invoice->id)->where('safe_code',FundsWaits::RENEWAL_CLOSED)->first();
        if (!$closed || $closed->action!=='renew') { return false; }
        $service=Service::whereKey($closed->service_id)->lockForUpdate()->first();
        $domain=Domain::whereKey($closed->domain_id)->lockForUpdate()->first();
        $peers=Operation::where('invoice_id',$invoice->id)->orderBy('id')->lockForUpdate()->get();
        $op=$peers->firstWhere('id',$closed->id);
        if (!$op || !$domain || !$service) { return false; }
        try {
            if (!FundsWaits::closedRenewal($op,$domain) || !RenewalAttempt::of($op)->closedBeforeSeal($op)) { return false; }
            RefundProof::requireUnsent($op,$domain);
            RefundPayment::requireLine($op,['domain'=>$domain,'service'=>$service,'invoices'=>collect([$invoice]),'items'=>$invoice->items]);
            return $peers->every(fn($peer)=>$peer->id===$op->id);
        } catch (\DomainException|DecryptException) { return false; }
    }

    public static function requireTotal(Invoice $invoice): void
    {
        $total=PricingRule::minor($invoice->total);
        if ($invoice->status==='cancelled' && $total!==0) { self::refuse('This would change a cancelled invoice total. Review the domain request and its payments on the Domains page.'); }
        if ($total<0) { self::refuse('Adjustment notes exceed invoice charges. Correct the charges or notes before saving.'); }
    }

    public static function refuse(string $message): never
    {
        if (self::notePage() || ($page=\Livewire\Livewire::current()) instanceof ListInvoices || $page instanceof TransactionsRelationManager) {
            \Filament\Notifications\Notification::make()->danger()->title('Change refused')->body($message)->send();
            throw (new \Filament\Support\Exceptions\Halt)->rollBackDatabaseTransaction();
        }
        if (request()->routeIs('api.v1.admin.*')) { abort(409,$message); }
        throw new \DomainException($message);
    }
}
