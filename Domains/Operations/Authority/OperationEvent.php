<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Authority;

/**
 * What happened to an operation. Operations::apply reads the stored states each event may leave and enter.
 * A claim is not a state: the claimed worker's attempt is on the ledger (Operations::worker) and the request stays queued.
 */
enum OperationEvent: string
{
    /** A new operation waits for payment or input, is ready or is held. */
    case Issue = 'issue';
    /** Paid transfer work waits for its code (reason Operations::CODE_WAIT). */
    case Wait = 'wait';
    /** The customer or staff changed the request's input. */
    case EditInputs = 'edit_inputs';
    /** A hold or a wait ends and the work is ready. */
    case Release = 'release';
    /** A worker claims the work on the ledger. The request is queued, and the claim advances the revision. */
    case Claim = 'claim';
    /** The claimed worker seals the send. From here the request is possibly sent and pending. */
    case Seal = 'seal';
    /** Work stops before a send, or a send is proven to have stopped. */
    case Hold = 'hold';
    /** An unsent worker returns its work to the queue or holds it. */
    case Defer = 'defer';
    /** A sent request waits for a registrar answer, or for the old registrar's approval of a transfer. */
    case Check = 'check';
    /** A worker or a read recorded the registrar's answer. */
    case Reply = 'reply';
    /** A worker's lease ended before it finished. */
    case Expire = 'expire';
    /** The result is unknown and staff review it. */
    case Review = 'review';
    /** A verified completion. */
    case Done = 'done';
    /** The request ends without completion. */
    case Close = 'close';
    /** A reason, evidence or revision change that keeps the state. */
    case Note = 'note';

    private const OPEN = ['waiting', 'queued', 'pending', 'held', 'uncertain'];
    private const WAITING = ['waiting', 'queued'];
    private const SENT = ['pending', 'uncertain', 'held'];

    /** The live transition table: [states it may leave, states it may enter]. Every event may also keep a state it may leave. */
    public function table(): array
    {
        return match ($this) {
            self::Issue => [[], ['waiting', 'queued', 'held']],
            self::Wait => [self::WAITING, ['waiting']],
            self::EditInputs => [[...self::WAITING, 'held'], [...self::WAITING, 'held']],
            self::Release => [[...self::WAITING, 'held'], ['queued']],
            self::Claim => [[...self::WAITING, 'held', 'uncertain'], ['queued']],
            self::Seal => [self::WAITING, ['pending']],
            self::Hold => [self::OPEN, ['held']],
            self::Defer => [[...self::WAITING, 'held'], ['queued', 'held']],
            self::Check => [self::SENT, ['pending', 'uncertain']],
            self::Reply => [self::SENT, ['queued', 'held', 'pending', 'uncertain', 'succeeded', 'rejected']],
            self::Expire => [['queued', 'pending'], ['uncertain', 'held']],
            self::Review => [self::OPEN, ['uncertain']],
            self::Done => [self::SENT, ['succeeded']],
            self::Close => [[...self::OPEN, 'rejected'], ['rejected']],
            self::Note => [[...self::OPEN, 'succeeded', 'rejected'], []],
        };
    }

    /** The state an event enters when the caller names none; null when the caller must choose. */
    public function target(): ?string
    {
        return match ($this) {
            self::Wait => 'waiting', self::Release, self::Claim => 'queued', self::Seal => 'pending',
            self::Hold => 'held', self::Expire, self::Review => 'uncertain', self::Done => 'succeeded', self::Close => 'rejected',
            default => null,
        };
    }

    public function permits(?string $from, string $to): bool
    {
        [$sources, $targets] = $this->table();
        return in_array($from, $sources, true) && ($to === $from || in_array($to, $targets, true));
    }
}
