<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use App\Models\{Invoice, InvoiceTransaction, Service};
use App\Services\Invoice\ProcessPaidInvoiceService;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeCancellation;
use Paymenter\Extensions\Servers\Domains\Models\Domain;

// A host finishes a paid invoice atomically. Core can open another transaction around each service save.
NativeCancellation::boot();
$preflight->cost = '6.00';
$locks = [];
DB::listen(static function ($query) use (&$locks, $prefix): void {
    if (str_contains($query->sql, 'for update') && preg_match('/ from `'.$prefix.'([a-z_]+)`/', $query->sql, $table)) {
        $locks[] = $table[1];
    }
});
foreach (['single', 'mixed', 'cancelled'] as $kind) {
    $name = placeholderComFixtureName('paid-save-'.$kind.'-placeholder.com');
    $cart = commerceCart($user);
    commerceAdd($cart, $product, $name);
    if ($kind === 'mixed') {
        $host = commerceHosting();
        $cart->items()->create(['product_id'=>$host->id, 'plan_id'=>$host->plans()->sole()->id,
            'quantity'=>1, 'config_options'=>[], 'checkout_config'=>[]]);
    }
    commerceCheckout($user, $cart)->assertHasNoErrors();
    $order = Domain::where('domain', $name)->sole()->operations()->sole();
    $service = $order->domain->service;
    $invoice = Invoice::findOrFail($order->invoice_id);
    if ($kind === 'cancelled') { $service->update(['status'=>'cancelled']); }
    // Stop at the boundary between a committed payment and its after-commit handler.
    DB::table('invoices')->where('id', $invoice->id)->update(['status'=>'paid']);
    InvoiceTransaction::create(['invoice_id'=>$invoice->id, 'amount'=>$invoice->total, 'fee'=>'0.00', 'status'=>'succeeded']);
    $process = static fn () => (new ProcessPaidInvoiceService)->handle($invoice->fresh());
    $before = $order->domain->fresh()->renewal_policy;
    DB::transaction(static function () use ($service, $process, $order, $before, &$locks): void {
        DB::beginTransaction();
        try {
            $process();
            same('active', $service->fresh()->status, 'The inner service save completed');
        } finally { DB::rollBack(); }
        same([$service->status, $before], [$service->fresh()->status, $order->domain->fresh()->renewal_policy],
            'Rolling back the savepoint removes activation and its late-payment evidence');
        $locks = [];
        $process();
        $prefix = ['invoices','invoice_items','orders','services','domains_domains','domains_operations','invoice_transactions'];
        $ordered = array_values(array_unique(array_intersect($locks, $prefix)));
        same($prefix, $ordered, 'The next save takes current invoice, order, service, domain and payment locks in order');
    });
    same(['active', null], [$service->fresh()->status, $service->fresh()->expires_at], 'Managed activation keeps its own calendar');
    if ($kind === 'mixed') { same('active', Service::where('product_id', $host->id)->sole()->status, 'Hosting activated'); }
    $sent = $writer->calls;
    $engine->execute($order->id);
    $engine->execute($order->id);
    same($kind === 'cancelled' ? 0 : 1, $writer->calls - $sent, 'Paid work sends once and respects a retained cancellation');
}
