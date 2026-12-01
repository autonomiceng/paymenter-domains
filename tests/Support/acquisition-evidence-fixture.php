<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

use Illuminate\Support\Facades\{Crypt, DB};
use Paymenter\Extensions\Servers\Domains\Data\{Money, SendState};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionAdmission, AcquisitionAttempt, AcquisitionLane, AcquisitionResult,
    AcquisitionResultSchema, AcquisitionWindow, AttemptToken, OperationSchema, OperationWriter, ReadToken, SealTerms, Transition, WireOutcome};
use Paymenter\Extensions\Servers\Domains\Services\FundsWaits;

/** These closure fixtures start from an already-confirmed provider shortfall. */
function fixtureAcquisitionFundsWait(Operation $operation, DateTimeImmutable $started): void
{
    DB::transaction(static function () use ($operation, $started): void {
        $current = Operation::whereKey($operation->id)->lockForUpdate()->firstOrFail();
        $current->update(['state' => 'held', 'safe_code' => 'registrar_balance_insufficient']);
        AcquisitionResult::schedule($current, AcquisitionLane::FundsWait,
            $started->modify('+'.FundsWaits::WAIT_DAYS.' days')->getTimestamp(), $started);
    });
}

/** Corrupt one persisted acquisition evidence row, bypassing the production writer only in the fixture. */
function changeAcquisitionEvidence(Operation $op, string $kind, Closure $change): Closure
{
    $attempt = $op->acquisitionAttemptFacts() ?? throw new LogicException('The fixture requires a purchase attempt.');
    $query = DB::table(OperationSchema::EVIDENCE)->where([
        'operation_id' => $op->id, 'attempt_id' => $attempt->token->attemptId, 'kind' => $kind,
    ]);
    $row = $query->sole();
    $facts = json_decode(Crypt::decryptString($row->evidence), true, 32, JSON_THROW_ON_ERROR);
    $target = DB::table(OperationSchema::EVIDENCE)->where('id', $row->id);
    $target->update(['evidence' => Crypt::encryptString(json_encode($change($facts), JSON_THROW_ON_ERROR))]);
    return static fn () => $target->update(['evidence' => $row->evidence]);
}

/** Reset the complete claim state of one disposable order between independent fixture cases. */
function restoreAcquisitionFixture(array $raw): void
{
    DB::transaction(static function () use ($raw): void {
        $steps = DB::table(OperationSchema::STEPS)->where('operation_id', $raw['id']);
        DB::table(OperationSchema::EVIDENCE)->where('operation_id', $raw['id'])->delete();
        DB::table(OperationSchema::ATTEMPTS)->whereIn('step_id', (clone $steps)->select('id'))->delete();
        $steps->delete();
        DB::table('domains_operations')->where('id', $raw['id'])->update($raw);
        if (AcquisitionAttempt::key($raw['action'])) {
            DB::table(AcquisitionResultSchema::TABLE)->where('operation_id', $raw['id'])->delete();
            AcquisitionResultSchema::insert((int) $raw['id']);
        }
    });
}


/** Fixture-only claim, seal and optional wire result, with the same records as a live worker. */
function fixturePurchaseAttempt(Operation $op, DateTimeImmutable $start, ?WireOutcome $reply = null,
    ?DateTimeImmutable $sealedAt = null, bool $seal = true): AttemptToken
{
    return DB::transaction(static function () use ($op, $start, $reply, $sealedAt, $seal): AttemptToken {
        $op = Operation::whereKey($op->id)->lockForUpdate()->firstOrFail();
        $end = ($sealedAt ?? $start)->modify('+300 seconds');
        $digest = hash('sha256', $op->operation_key);
        $writer = OperationWriter::at($start);
        $token = $writer->claim((int) $op->id, AcquisitionAttempt::key($op->action), $end, ['digest' => $digest, 'funding' => []]);
        if (!$token instanceof AttemptToken) { throw new LogicException('Could not claim the fixture purchase.'); }
        if (!$seal) { return $token; }
        $origin = AcquisitionAdmission::FirstClaim;
        $authority = $writer->recordAcquisitionAdmission((int) $op->id, $origin, 1, $token, []);
        $window = new AcquisitionWindow(1, $origin->value, null, $authority, $start, $end, null, 'write_rate_limited');
        $terms = new SealTerms($op->transition_revision, $digest, new Money($op->amount, $op->currency), 'standard', $end);
        $writer = OperationWriter::at($sealedAt ?? $start);
        same(Transition::Applied, $writer->seal($token, $terms, ['window' => $window->seal(true), 'funding' => []]), 'Fixture purchase seals');
        if ($reply?->sendState !== SendState::DefinitelyUnsent) {
            same(Transition::Applied, $writer->consumeGrant($token), 'Fixture purchase spends its grant');
        }
        if ($reply) {
            same(Transition::Applied, $writer->recordReply($token, $reply), 'Fixture purchase retains its reply');
        }
        return $token;
    });
}

function sealTransferForPolling(Operation $op, int $start, ?int $readingUntil = null, ?array $reply = null): Operation
{
    DB::transaction(static function () use ($op, $start, $readingUntil, $reply): void {
        $op->refresh();
        $reply ??= array_intersect_key($op->acquisitionAttempt()?->attempt() ?? [], ['execution' => true, 'corrections' => true]);
        restoreAcquisitionFixture(array_replace($op->getRawOriginal(), [
            'attempt' => null, 'started_at' => null, 'lease_expires_at' => null, 'request_fingerprint' => null,
        ]));
        $token = fixturePurchaseAttempt($op, new DateTimeImmutable('@'.$start), WireOutcome::reply(SendState::Sent, 'pending', $reply));
        if ($readingUntil !== null) {
            $until = new DateTimeImmutable('@'.$readingUntil);
            $reader = OperationWriter::at($until->modify('-120 seconds'));
            expect($reader->openRead($token, $until) instanceof ReadToken, 'Fixture transfer reserves a read');
        }
    });
    return $op->refresh();
}
