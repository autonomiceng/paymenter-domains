<?php
// Enom 444f31c request-gates/provider-disposition/transfer-codes; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Models\ProfileContactOperation;
use Paymenter\Extensions\Servers\Domains\Services\{OperationClaims, ProfileContactSchema, RefundProof};

$fixtureRetainedTransfer = true;
require __DIR__.'/Support/transfer-dispatch-fixture.php';
$assertTransferGuards(1);
$assertTransferDispatch(1);
// A saved contact from the original claim still binds an unsent refund after clearing the transfer code.
ProfileContactSchema::install();
$op = $newTransfer(placeholderComFixtureName('transfer-saved-contact-return-placeholder.com'), 1);
$makeTransfer(1, durableContact: true);
$state->funds = '1.00';
$held = $engine->execute($op->id);
same(['held', 'registrar_balance_insufficient'], [$held->state, $held->safe_code], 'The transfer remains unsent and refundable');
$profile = ProfileContactOperation::where('operation_id', $held->id)->sole();
same(['verified', $held->acquisitionAttempt()->claimKey(), OperationClaims::payloadDigest($held)],
    [$profile->state, $profile->attempt['parent_claim'], $profile->payload_digest], 'The durable contact binds the held transfer claim');
$role = App\Models\Role::create(['name' => 'Transfer returns', 'permissions' => ['admin.domains.manage', 'admin.invoices.update']]);
$staff = commerceUser();
$staff->update(['role_id' => $role->id]);
same(['amount' => $held->amount, 'currency' => 'USD'], $refunds->refundHeld($staff, $held->id, 'customer_cancelled'),
    'The saved contact still allows one exact refund');
$closed = $held->fresh();
expect(!array_key_exists('epp', $closed->payload), 'An unsent closure with a saved contact clears the code');
same($profile->payload_digest, $profile->fresh()->payload_digest, 'Closure preserves the original contact binding');
same(null, $refunds->creditRejected($closed->id), 'Replay cannot refund a second time');
DB::table('domains_profile_operations')->where('id', $profile->id)->update(['payload_digest' => str_repeat('0', 64)]);
commerceReject(fn () => RefundProof::requireUnsent($closed, $closed->domain));
echo "NameSilo transfer one-use dispatch and uncertainty passed.\n"; $nativeSuccessful=true;
