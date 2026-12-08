<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money\Native;

use App\Admin\Resources\AdjustmentNoteResource\Pages\{CreateAdjustmentNote, EditAdjustmentNote, ListAdjustmentNotes};
use App\Admin\Resources\InvoiceResource\Pages\{EditInvoice, ListInvoices, ViewInvoice};
use App\Admin\Resources\InvoiceResource\RelationManagers\{AdjustmentNotesRelationManager, TransactionsRelationManager};
use App\Enums\AdjustmentNoteStatus;
use App\Models\{AdjustmentNote, Invoice, InvoiceItem, InvoiceTransaction};
use Filament\Actions\Action;
use Filament\Actions\Events\ActionCalling;
use Illuminate\Support\Facades\{DB, Event};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Services\PricingRule;

final class InvoiceTotals
{
    public static function boot(): void
    {
        Action::configureUsing(static function (Action $action): void {
            if ($action->getName()==='cancel') { $action->databaseTransaction(fn()=>self::cancelAction($action)); }
            if (in_array($action->getName(),['delete','deleteBulk','void'],true)) {
                $action->databaseTransaction(fn()=>($page=$action->getLivewire()) instanceof AdjustmentNotesRelationManager || $page instanceof EditAdjustmentNote || $page instanceof ListAdjustmentNotes);
            }
        });
        \Filament\Facades\Filament::getPanel('admin')?->databaseTransactions(fn()=>($page=\Livewire\Livewire::current()) instanceof EditInvoice || $page instanceof CreateAdjustmentNote || $page instanceof EditAdjustmentNote);
        Event::listen(ActionCalling::class,static function (Action $action): void {
            if (self::cancelAction($action) && !auth()->user()?->hasPermission('admin.invoices.update')) {
                self::refuse('You cannot cancel this invoice. Ask billing staff to cancel it.');
            }
            if ($action->getName()==='refund' && $action->getLivewire() instanceof TransactionsRelationManager
                && ($payment=$action->getRecord()) instanceof InvoiceTransaction && Operation::where('invoice_id',$payment->invoice_id)->exists()) {
                self::refuse('This invoice includes a domain request. Return payment from the request on the Domains page.');
            }
        });
        foreach ([AdjustmentNote::class, InvoiceItem::class] as $model) {
            $model::saving(fn($row)=>self::guard($row,false));
            $model::deleting(fn($row)=>self::guard($row,true));
        }
    }

    private static function cancelAction(Action $action): bool
    {
        return $action->getName()==='cancel' && (($page=$action->getLivewire()) instanceof ViewInvoice || $page instanceof ListInvoices)
            && ($invoice=$action->getRecord()) instanceof Invoice && Operation::where('invoice_id',$invoice->id)->exists();
    }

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
        if (!DB::transactionLevel()) { self::refuse('This invoice change must be saved together with its total. Open the invoice in the panel and retry.'); }
        if ($row->exists && $row->isDirty(['id','invoice_id'])) { self::refuse('Issued invoice entries cannot be moved. Correct the invoice with an adjustment note instead.'); }
        $invoice=self::lock(Invoice::whereKey($row->invoice_id)->lockForUpdate()->firstOrFail());
        $relation=$row instanceof AdjustmentNote?'adjustmentNotes':'items';
        $previous=$invoice->{$relation}->firstWhere('id',$row->getRawOriginal('id'));
        if ($row->exists && !$previous) { self::refuse('This invoice entry changed. Refresh the invoice before retrying.'); }
        if ($row instanceof AdjustmentNote && $previous && Operation::where('invoice_id',$invoice->id)->where('funding->waiver_note',$previous->id)->lockForUpdate()->first('id')) {
            self::refuse('This credit note closed a domain charge. Keep it and review the request on the Domains page.');
        }
        if ($row instanceof AdjustmentNote && !$row->exists && $row->status===null) { $row->status=AdjustmentNoteStatus::Active; }
        $rows=$invoice->{$relation}->reject(fn($entry)=>$previous && $entry->id===$previous->id);
        if (!$delete) {
            $next=(new ($row::class))->setRawAttributes($previous?array_replace($previous->getAttributes(),$row->getDirty()):$row->getAttributes());
            $rows->push($next);
        }
        $invoice->setRelation($relation,$rows);
        self::requireTotal($invoice);
        $row->setRelation('invoice',$invoice);
    }

    public static function requireTotal(Invoice $invoice): void
    {
        $total=PricingRule::minor($invoice->total);
        if ($invoice->status==='cancelled' && $total!==0) { self::refuse('This would change a cancelled invoice total. Review the domain request and its payments on the Domains page.'); }
        if ($total<0) { self::refuse('Adjustment notes exceed invoice charges. Correct the charges or notes before saving.'); }
    }

    public static function refuse(string $message): never
    {
        $page=\Livewire\Livewire::current();
        if ($page instanceof EditInvoice || $page instanceof ViewInvoice || $page instanceof ListInvoices || $page instanceof TransactionsRelationManager
            || $page instanceof AdjustmentNotesRelationManager || $page instanceof CreateAdjustmentNote || $page instanceof EditAdjustmentNote || $page instanceof ListAdjustmentNotes) {
            \Filament\Notifications\Notification::make()->danger()->title('Change refused')->body($message)->send();
            throw (new \Filament\Support\Exceptions\Halt)->rollBackDatabaseTransaction();
        }
        throw new \DomainException($message);
    }
}
