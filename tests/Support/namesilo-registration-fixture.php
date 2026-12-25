<?php
// Synthetic NameSilo registration setup; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/registration-fixture.php';
require_once __DIR__.'/namesilo-account-guard.php';
use Paymenter\Extensions\Servers\Domains\Models\Domain;
activeFixtureSeller($fixturePorts,'com',(int)\Paymenter\Extensions\Servers\Domains\Models\SalesPolicy::where('tld','com')->value('revision'), $tlds[1]->server_id, true, true); $nsProduct = $native->product($tlds[1], 'register');
$nsNew = static function ($name) use ($nsProduct, $user, $admission) {
    $cart = commerceCart($user); commerceAdd($cart, $nsProduct, $name); readyCheckout($cart, $admission);
    $op = Domain::where('domain', $name)->sole()->operations()->sole();
    Illuminate\Support\Facades\DB::table('invoices')->where('id', $op->invoice_id)->update(['status' => 'paid']);
    App\Models\InvoiceTransaction::create(['invoice_id' => $op->invoice_id, 'amount' => $op->amount, 'fee' => '0.00', 'status' => 'succeeded']); return $op;
};
$binding = $bindingFor(1);
if (($fixtureEnvironment ?? null) === \Paymenter\Extensions\Servers\Domains\Data\Environment::Live) { approvedNameSiloLiveFixture($binding->serverId); }
$exchange = static function ($origin, $command, $parameters, $timeout) use ($registration): string {
    same(0, Illuminate\Support\Facades\DB::transactionLevel(), 'All profile/purchase/follow-up work outside locks');
    expect(in_array($origin, ['https://ote.namesilo.com/api', 'https://ote.namesilo.com/apibatch'], true), 'Fixed OTE origin; each wire test checks its route'); expect($timeout > 0 && $timeout <= 25000, 'Bounded request');
    if($command==='contactList'&&$parameters===[]){return json_encode(['request'=>['operation'=>'contactList'],'reply'=>['code'=>300,'contact'=>[['contact_id'=>'900','default_profile'=>'1','email'=>'expected@example.com']]]]);}
    $registration->calls[] = $command; $reply = ['code' => 300, 'detail' => 'synthetic'];
    if ($command === 'contactAdd') { $registration->profile = $parameters; $reply['contact_id'] = (string) ++$registration->id; }
    elseif ($command === 'contactList') {
        $fields = ['first_name', 'last_name', 'company', 'address', 'address2', 'city', 'state', 'zip', 'country', 'email', 'phone'];
        $nexus = array_intersect_key($registration->profile, array_flip(['usnc','usap']));
        $row = array_combine($fields, array_values(array_diff_key($registration->profile,$nexus))) + $nexus;
        $row += ['contact_id' => (string) $registration->id, 'default_profile' => $registration->mode === 'default' ? '1' : '0'];
        if ($registration->mode === 'wrongcontact') { $row['email'] = 'other@example.com'; }
        if (in_array($registration->mode, ['hyphenphone', 'wrongphone'], true)) {
            $row['phone'] = substr($row['phone'], 0, 3).'-'.substr($row['phone'], 3, 3).'-'.substr($row['phone'], 6);
            if ($registration->mode === 'wrongphone') { $row['phone'][0] = $row['phone'][0] === '2' ? '3' : '2'; }
        }
        if ($registration->mode === 'missingphone') { unset($row['phone']); }
        $reply['contact'] = $row;
        if ($registration->mode === 'authoritydrift') {
            $current = Domain::where('domain', $registration->query->name)->sole()->operations()->sole();
            $current->update(['policy' => $current->policy + ['diagnostic_drift' => true]]);
        }
    } elseif ($command === 'registerDomain') {
        same((string) $registration->id, $parameters['contact_id'], 'Fresh proven profile only');
        same(0, $parameters['auto_renew'], 'Purchase disables auto-renew'); $registration->private = !str_ends_with($parameters['domain'], '.us');
        same((int) $registration->private, $parameters['private'], 'Included privacy except on .us');
        if ($registration->mode === 'unknown') { return '{}'; }
        $reply += ['domain' => $parameters['domain'], 'order_amount' => $registration->mode === 'amount' ? '1000000000000000000.00' : '99.00'];
        $reply['code'] = in_array($registration->mode, ['301', '302'], true) ? (int) $registration->mode : 300;
    } elseif ($command === 'getDomainInfo') {
        if ($registration->mode === 'lost') { throw new RuntimeException('Synthetic readback loss'); }
        if ($registration->mode === 'rereadfail' && in_array('removeAutoRenewal', $registration->calls, true)) { throw new RuntimeException('Synthetic follow-up readback loss'); }
        $removed = in_array('removeAutoRenewal', $registration->calls, true);
        $reply += ['created' => '2026-10-18', 'expires' => '2027-10-18', 'status' => 'Active', 'locked' => 'Yes', 'private' => $registration->private && $registration->mode !== 'public' ? 'Yes' : 'No',
            'auto_renew' => in_array($registration->mode, ['stillon', 'rereadfail'], true) || ($registration->mode === 'remove' && !$removed) ? 'Yes' : 'No',
            'nameservers' => [['nameserver' => 'ns2.provider.example'], ['nameserver' => 'ns1.provider.example']],
            'contact_ids' => array_fill_keys(['billing', 'technical', 'registrant', 'administrative'], (string) $registration->id)];
        if ($registration->mode === 'missingprivacy') { unset($reply['private']); }
        if ($registration->mode === 'badexpiry') { $reply['expires'] = 'not-a-date'; }
        if ($registration->mode === 'mismatch') { $reply['nameservers'][0]['nameserver'] = 'ns3.provider.example'; }
        if ($registration->mode === 'badns') { $reply['nameservers'] = ['nameserver' => 'invalid']; }
    } elseif ($command !== 'removeAutoRenewal') { throw new LogicException('Unexpected protocol command'); }
    return json_encode(['request' => ['operation' => $command], 'reply' => $reply], JSON_THROW_ON_ERROR);
};
/** Fails each query of $read in turn: a database error must leave as itself, never as a refusal or the registrar's answer. */
$everyQueryFails = static function (Closure $read): void {
    $at = $seen = 0; $sql = '';
    Illuminate\Support\Facades\DB::listen(static function ($query) use (&$at, &$seen, &$sql): void {
        if (++$seen === $at) { $sql = $query->sql; throw new Illuminate\Database\QueryException('sqlite', $query->sql, [], new PDOException('Synthetic lock timeout')); }
    });
    for ($at = 1; ; $at++) {
        $seen = 0; $thrown = null;
        try { $read(); } catch (Throwable $error) { $thrown = $error::class; }
        if ($seen < $at) { break; }
        same(Illuminate\Database\QueryException::class, $thrown, 'The database error leaves as itself: '.$sql);
    }
    same(null, $thrown, 'With no database error the read succeeds'); expect($at > 10, 'The read runs its own account checks');
    $at = 0;
};
