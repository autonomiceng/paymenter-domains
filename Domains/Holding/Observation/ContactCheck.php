<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Observation;

/** One contact decision for the list, detail pages and notices. A deadline alone never proves suspension. */
enum ContactCheck
{
    case Quiet;
    case Undated;
    case DeadlineUnknown;
    case Scheduled;
    case Suspended;
    case UpdateContacts;

    public static function of(array $check): self
    {
        return match (true) {
            ($check['suspension'] ?? null) === 'contacts' => self::UpdateContacts,
            ($check['suspension'] ?? null) === 'email' => self::Suspended,
            ($check['required'] ?? null) !== true => self::Quiet,
            ($check['deadline_unknown'] ?? false) => self::DeadlineUnknown,
            isset($check['due']) => self::Scheduled,
            // Old undated flags mixed bare Unverified with Pending Suspension. Wait for the next read.
            isset($check['request']) => self::Undated,
            default => self::Quiet,
        };
    }

    /** Save only confirmed facts. A continuous check keeps its notice identity through missed reads. */
    public static function record(?array $answer, ?array $last, \DateTimeImmutable $now): ?array
    {
        if (!isset($answer['required']) && !isset($answer['suspension'])) {
            return self::of($last ?? []) === self::Quiet ? null : self::stale($last);
        }
        $needed = $answer['required'] === true || $answer['suspension'] === 'email';
        $email = $answer['email'] ?? null;
        $email = $needed && is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
        $prior = $last['destination'] ?? $last['email'] ?? null;
        $request = $last['request'] ?? null;
        if ($needed && (!$request || ($email && $prior && $prior !== $email))) { $request = bin2hex(random_bytes(12)); }
        return [
            'required' => $answer['required'], 'suspension' => $answer['suspension'],
            'due' => $needed ? ($answer['due'] ?? null) : null, 'email' => $email,
            'deadline_unknown' => $answer['deadline_unknown'] ?? false,
            'request' => $needed ? $request : null, 'checked_at' => $now->getTimestamp(),
            // A fresh check may omit the address. The previous one is for comparison only.
            'destination' => $needed ? ($email ?? $prior) : null,
        ];
    }

    /** Only a complete answer replaces known facts. Age them on a failed read or a contact change. */
    public static function stale(array $last): array
    {
        $last['checked_at'] = null;
        return $last;
    }

    /** Keep the risk visible while withholding an unconfirmed address and date, including on upgrade. */
    public static function visible(array $check): array
    {
        unset($check['destination']);
        if (array_key_exists('checked_at', $check) && $check['checked_at'] === null) {
            if (isset($check['due'])) { $check['deadline_unknown'] = true; }
            $check['due'] = $check['email'] = null;
        }
        return $check;
    }
}
