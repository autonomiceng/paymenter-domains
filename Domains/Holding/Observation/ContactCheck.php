<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Observation;

/** One contact decision for the list, detail pages and notices. A deadline alone never proves suspension. */
enum ContactCheck
{
    case Quiet;
    case Undated;
    case Scheduled;
    case Suspended;
    case UpdateContacts;

    public static function of(array $check): self
    {
        return match (true) {
            ($check['suspension'] ?? null) === 'contacts' => self::UpdateContacts,
            ($check['suspension'] ?? null) === 'email' => self::Suspended,
            ($check['required'] ?? null) !== true => self::Quiet,
            isset($check['due']) => self::Scheduled,
            // Old undated flags mixed bare Unverified with Pending Suspension. Wait for the next read.
            isset($check['request']) => self::Undated,
            default => self::Quiet,
        };
    }

    /** Save only confirmed facts. A continuous check keeps its notice identity through missed reads. */
    public static function record(?array $answer, ?array $last, \DateTimeImmutable $now): ?array
    {
        if ($answer === null) { return self::of($last ?? []) === self::Quiet ? null : self::stale($last); }
        $needed = $answer['required'] === true || $answer['suspension'] === 'email';
        $email = $answer['email'] ?? null;
        $email = $needed && is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
        $changed = $email && isset($last['email']) && $last['email'] !== $email;
        return [
            'required' => $answer['required'], 'suspension' => $answer['suspension'],
            'due' => $needed ? ($answer['due'] ?? null) : null, 'email' => $email,
            'deadline_unknown' => $answer['deadline_unknown'] ?? false,
            'request' => $needed ? (!$changed && isset($last['request']) ? $last['request'] : bin2hex(random_bytes(12))) : null,
            'checked_at' => $now->getTimestamp(),
        ];
    }

    public static function stale(array $last): array
    {
        return ['checked_at'=>null, 'email'=>null, 'due'=>null] + $last;
    }
}
