<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Authority;

/**
 * What happened to an operation. Operations::apply reads the stored states each event may leave and enter.
 * States are today's stored names; a later change renames them without changing these events.
 */
enum OperationEvent: string
{
    /** A new operation waits for payment or input, is ready or is held. */
    case Issue = 'issue';
    /** Ready work waits for payment or input again. */
    case Wait = 'wait';
    /** The customer or staff changed the request's input. */
    case EditInputs = 'edit_inputs';
    /** A hold or a wait ends and the work is ready. */
    case Release = 'release';
    /** A worker claims the work. A renewal claim keeps its state and advances the revision. */
    case Claim = 'claim';
    /** The claimed worker seals the send. */
    case Seal = 'seal';
    /** Work stops before a send, or a send is proven to have stopped. */
    case Hold = 'hold';
    /** An unsent worker returns its work to the queue or holds it. */
    case Defer = 'defer';
    /** A sent request waits for a registrar answer. A transfer that needs action is still stored as held. */
    case Check = 'check';
    /** A worker or a read recorded the registrar's answer. */
    case Reply = 'reply';
    /** A claim's lease ended before its worker finished. */
    case Expire = 'expire';
    /** The result is unknown and staff review it. */
    case Review = 'review';
    /** A verified completion. */
    case Done = 'done';
    /** The request ends without completion. */
    case Close = 'close';
    /** A reason, evidence or revision change that keeps the state. */
    case Note = 'note';

    private const OPEN = ['awaiting_payment', 'awaiting_code', 'queued', 'running', 'pending', 'held', 'uncertain'];
    private const WAITING = ['awaiting_payment', 'awaiting_code', 'queued'];
    private const SENT = ['running', 'pending', 'uncertain', 'held'];

    /** The live transition table: [states it may leave, states it may enter]. Every event may also keep a state it may leave. */
    public function table(): array
    {
        return match ($this) {
            self::Issue => [[], ['awaiting_payment', 'awaiting_code', 'queued', 'held']],
            self::Wait => [self::WAITING, ['awaiting_payment', 'awaiting_code']],
            self::EditInputs => [[...self::WAITING, 'held'], [...self::WAITING, 'held']],
            self::Release => [[...self::WAITING, 'held'], ['queued']],
            self::Claim => [[...self::WAITING, 'held', 'running', 'uncertain'], ['running']],
            self::Seal => [['queued', 'awaiting_payment', 'running'], ['running']],
            self::Hold => [self::OPEN, ['held']],
            self::Defer => [['queued', 'awaiting_payment', 'running', 'held'], ['queued', 'held']],
            self::Check => [self::SENT, ['pending', 'uncertain', 'held']],
            self::Reply => [self::SENT, ['queued', 'held', 'pending', 'uncertain', 'succeeded', 'rejected', 'disposed']],
            self::Expire => [['running'], ['uncertain', 'held']],
            self::Review => [self::OPEN, ['uncertain']],
            self::Done => [self::SENT, ['succeeded']],
            // Cancelled is written only outside apply (old demo cleanup, the consumer fixture's containment); staff still close it.
            self::Close => [[...self::OPEN, 'cancelled', 'rejected', 'disposed'], ['rejected', 'disposed']],
            self::Note => [[...self::OPEN, 'cancelled', 'succeeded', 'rejected', 'disposed'], []],
        };
    }

    /** The state an event enters when the caller names none; null when the caller must choose. */
    public function target(): ?string
    {
        return match ($this) {
            self::Wait => 'awaiting_code', self::Release => 'queued', self::Claim, self::Seal => 'running',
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
