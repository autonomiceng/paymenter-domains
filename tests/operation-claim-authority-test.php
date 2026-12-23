<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Each mutation retains its own genuine native invoice and payment.
require __DIR__.'/Support/operation-claims.php';
require_once __DIR__.'/Support/fixture-cases.php';
use App\Models\InvoiceTransaction;
use Illuminate\Support\Facades\DB;
// Payment reversal, authority generation, reservation, owner, paused processing, payload and cancellation
// each change during preflight from the one prepared claim fixture; the reset restores rows and fakes after each.
$other = commerceUser();
foreach (['reversal', 'generation', 'reservation', 'owner', 'pause', 'payload', 'cancel'] as $change) {
    $cases[$change] = static function () use ($change, $new, $preflight, $assertNoSend, $bindings, $other, $ports): void {
        $op = $new('changed-'.$change.'.example.com');
        $preflight->during = static function ($claimed, $domain) use ($change, $bindings, $other) {
            match ($change) {
                'reversal' => InvoiceTransaction::create(['invoice_id' => $claimed->invoice_id, 'amount' => '-0.01', 'fee' => '0.00', 'status' => 'succeeded']),
                'generation' => DB::table('domains_domains')->where('id', $domain->id)->update(['authority_generation' => 2]),
                'reservation' => DB::table('domains_domains')->where('id', $domain->id)->update(['reservation_name' => null]),
                'owner' => DB::table('services')->where('id', $domain->service_id)->update(['user_id' => $other->id]),
                'pause' => $bindings->setProcessing($domain->server_id, false),
                'payload' => $claimed->fresh()->update(['payload' => $claimed->payload + ['changed' => true]]),
                'cancel' => App\Models\ServiceCancellation::create(['service_id' => $domain->service_id, 'reason' => 'Synthetic', 'type' => 'end_of_period']),
            };
        };
        $result = $assertNoSend($op); same('absent', ($result->acquisitionAttempt()?->attempt() ?? [])['seal'], 'Authority changes block final seal');
        $preflight->during = null; if ($change === 'pause') {
            $bindings->setProcessing($op->server_id,true,syntheticActivation());
            $b=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$op->server_id)->sole());
            $q=new \Paymenter\Extensions\Servers\Domains\Catalogue\Query($b,[$op->domain->tld],'register');
            $ports->apply(\Paymenter\Extensions\Servers\Domains\Catalogue\Edit::republish($b,$op->domain->tld),$ports->readOffers($q,\Paymenter\Extensions\Servers\Domains\Catalogue\Context::Staff)[0]->revision);
        }
    };
}
// A second claim of a running request gets no worker and changes nothing. A funding change before seal is the reversal case.
$cases['competing claim'] = static function () use ($new, $claims): void {
    $op = $new('competing-claim.example.com');
    $claims->claim($op->id); $claimed = $op->fresh();
    same(null, $claims->claim($op->id), 'A competing claim gets no worker');
    $current = $op->fresh();
    same([$claimed->state, $claimed->transition_revision, $claimed->acquisitionAttemptFacts()?->claimUntil?->getTimestamp()],
        [$current->state, $current->transition_revision, $current->acquisitionAttemptFacts()?->claimUntil?->getTimestamp()], 'The refused claim changes nothing');
};
nativeFixtureCases($cases, compact('clock', 'preflight', 'writer', 'engine', 'claims', 'bindings', 'ports', 'user'));
$nativeSuccessful=true;echo "Native operation claim scenario passed.\n";
