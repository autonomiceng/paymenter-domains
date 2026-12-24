<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Support;

use Illuminate\Support\Facades\Log;
use Paymenter\Extensions\Servers\Domains\Registrars\SendFailure;

/** An error nobody planned for: its cause is logged and the reader is told what to do. A DomainException is an answer, not an error, but an error it wraps is logged. */
final class UnexpectedError
{
    public const STAFF = 'Try again or ask your site admin.';
    public const CUSTOMER = 'We couldn’t save your changes. Try again or contact support.';

    /** $general: the reader gets a general sentence instead of a refusal's own words, so staff find the refusal here by the place it was thrown. */
    public static function log(\Throwable $error, string $task, int|string|null $record = null, bool $general = false): void
    {
        $refusal = $error;
        while ($error instanceof \DomainException) { $error = $error->getPrevious(); }
        if ($error !== null) { Log::warning('Domains '.$task.' failed.', ['record' => $record, ...self::cause($error)]); }
        elseif ($general) { Log::info('Domains '.$task.' refused.', ['record' => $record, ...self::cause($refusal)]); }
    }
    /** The sentence under a failed save. $refused replaces a refusal's own words where they are not written for this reader. */
    public static function explain(\Throwable $error, string $task, int|string|null $record = null, ?string $refused = null, string $failed = self::STAFF): string
    {
        self::log($error, $task, $record, $refused !== null);
        return $error instanceof \DomainException ? $refused ?? $error->getMessage() : $failed;
    }
    /** Never the message: it can hold customer details. The place is ours, since a database error is thrown inside the framework. */
    public static function cause(\Throwable $error): array
    {
        $root = dirname(__DIR__).'/'; $frames = [['file' => $error->getFile(), 'line' => $error->getLine()], ...$error->getTrace()];
        $ours = collect($frames)->first(static fn (array $frame): bool => str_starts_with($frame['file'] ?? '', $root)) ?? $frames[0];
        // A registrar call that got no answer adds its fixed kind, such as "http 502".
        return ['exception_class' => $error::class, 'file' => str_replace($root, '', $ours['file']), 'line' => $ours['line'],
            ...($error->getPrevious() instanceof SendFailure ? ['kind' => $error->getPrevious()->category] : [])];
    }
}
