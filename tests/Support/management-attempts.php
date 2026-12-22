<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

use Illuminate\Support\Facades\{Crypt, DB};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Data\Money;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AttemptToken, ManagementEvidenceKind, OperationAttempts, OperationSchema, OperationWriter, ReadToken, SealTerms, StepKey, Transition};

/** A management claim taken at $at with a lease until $until, as a worker that stopped before its seal leaves it. */
function fixtureManagementClaim(Operation $op, DateTimeImmutable $at, DateTimeImmutable $until): AttemptToken
{
    $token = DB::transaction(fn () => OperationWriter::at($at)->claim((int) $op->id, StepKey::management(), $until));
    expect($token instanceof AttemptToken, 'The management fixture claims its step');
    $op->reloadManagementAttempt();
    return $token;
}

/** Failed unsent preparation tries, each put back in the queue by the writer at one of $times, oldest first. */
function fixtureManagementDeferrals(Operation $op, array $times): void
{
    foreach ($times as $at) {
        $token = fixtureManagementClaim($op, $at, $at->modify('+1 second'));
        expect(DB::transaction(fn () => OperationWriter::at($at)->releasePreSeal($token) === Transition::Applied
            ? OperationWriter::at($at)->restoreManagementPreparation($token) : null) === Transition::Applied, 'The management fixture defers its claim');
    }
    $op->reloadManagementAttempt();
}

/**
 * A management attempt sealed at $at, unless one is already sealed, then each of $reads as a finished readback.
 * A confirmed final read settles the attempt as succeeded; otherwise it stays possibly sent.
 */
function fixtureManagementSeal(Operation $op, DateTimeImmutable $at, array $reads = []): void
{
    $writer = OperationWriter::at($at);
    $op->reloadManagementAttempt();
    $token = $op->managementAttempt()?->facts?->token ?? fixtureManagementClaim($op, $at, $at->modify('+360 seconds'));
    DB::transaction(function () use ($writer, $token, $op, $at, $reads): void {
        if (!OperationAttempts::attempt($token, true)?->sealed()) {
            $terms = new SealTerms((int) $op->transition_revision, hash('sha256', 'fixture|'.$op->operation_key), new Money('0.00', 'USD'), 'management', $at->modify('+60 seconds'));
            expect($writer->seal($token, $terms) === Transition::Applied && $writer->consumeGrant($token) === Transition::Applied, 'The management fixture seals its claim');
        }
        foreach ($reads as $i => $entry) {
            $read = $writer->openManagementRead($token, $at->modify('+60 seconds'), ['mode'=>'ordinary']);
            $final = $i === array_key_last($reads) && ($entry['confirmed'] ?? false) === true;
            expect($read instanceof ReadToken && $writer->finishManagementRead($read, ['readback'=>$entry, 'refused'=>false], $final ? 'succeeded' : null) === Transition::Applied,
                'The management fixture records its readback');
            $writer->closeRead($read);
        }
    });
    $op->reloadManagementAttempt();
}

/** Fixture-only removal of the step, attempt and evidence rows of $ids, so the operations themselves can be removed. */
function fixtureDeleteOperationLedger(array $ids): void
{
    $steps = DB::table(OperationSchema::STEPS)->whereIn('operation_id', $ids)->pluck('id');
    DB::table(OperationSchema::EVIDENCE)->whereIn('operation_id', $ids)->delete();
    DB::table(OperationSchema::ATTEMPTS)->whereIn('step_id', $steps)->delete();
    DB::table(OperationSchema::STEPS)->whereIn('id', $steps)->delete();
}

/** Fixture-only adjustment of saved, encrypted registrar evidence. */
function fixtureManagementReadback(Operation $op, array $entry): void
{
    $rows = DB::table(OperationSchema::EVIDENCE)->where(['operation_id'=>$op->id, 'kind'=>ManagementEvidenceKind::Readback->value]);
    $record = $rows->sole();
    $evidence = json_decode(Crypt::decryptString($record->evidence), true, 32, JSON_THROW_ON_ERROR);
    $rows->update(['evidence'=>Crypt::encryptString(json_encode([...$evidence, 'readback'=>$entry], JSON_THROW_ON_ERROR))]);
}
