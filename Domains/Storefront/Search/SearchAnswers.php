<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Storefront\Search;

use Illuminate\Support\Facades\{Cache, Log};
use Paymenter\Extensions\Servers\Domains\Data\{Capability, Evidence, Support};
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferRestriction;

/**
 * What a registrar or the registry said about a name, kept for five minutes for the shop's search and the transfer page it
 * links to, so neither that link nor Back from the cart asks anybody again.
 * Only accepted answers: never an error, a busy row or a late reply, and never a price, a sale rule or a reservation, which
 * each search works out afresh. Add to cart, Pay and the registration ask the registrar live. An entry belongs to one account
 * binding, so another account misses it. A failing cache means a live read.
 */
final class SearchAnswers
{
    public const SECONDS = 300;
    /** @var array<string, array> */
    private array $new = [];

    /** @param array<string, ?string> $accounts by name @param array<string, mixed> $kept by key */
    private function __construct(private readonly array $accounts, private readonly array $kept) {}

    /** @param array<string, ?string> $accounts each name's account fingerprint; read in one call */
    public static function read(array $accounts): self
    {
        $keys = [];
        foreach ($accounts as $name => $account) {
            if ($account !== null) { $keys[] = self::key($account, (string) $name); $keys[] = self::key($account, (string) $name, 'transfer'); }
        }
        try { return new self($accounts, $keys === [] ? [] : Cache::many($keys)); }
        catch (\Throwable $error) { self::failed($error); return new self($accounts, []); }
    }

    /** Whether a search for this name needs no registrar. A registered name that was typed also needs its transfer answer. */
    public function holds(string $name, bool $typed): bool
    {
        $account = $this->accounts[$name] ?? null; $kept = $account === null ? null : $this->availability($account, $name);
        if ($kept === null) { return false; }
        return !$typed || $kept->available !== false || $kept->premium !== false || $this->transfer($account, $name) !== null;
    }

    /** Whether the transfer page needs nobody for this name: its search found it registered and checked its transfer. */
    public function holdsTransfer(string $name): bool
    {
        $account = $this->accounts[$name] ?? null; $kept = $account === null ? null : $this->availability($account, $name);
        return $kept?->available === false && $kept->premium === false && $this->transfer($account, $name) !== null;
    }

    /** Whether the name is free, premium and for which years; null when it has to be asked. */
    public function availability(string $account, string $name): ?Evidence
    {
        $kept = $this->kept[self::key($account, $name)] ?? null;
        if (!is_array($kept) || !is_bool($kept['available'] ?? null)) { return null; }
        return new Evidence(available: $kept['available'], premium: $kept['premium'],
            registrationTerms: $kept['terms'] === null ? null : new Capability(Support::Supported, $kept['terms']));
    }

    public function keepAvailability(string $account, string $name, Evidence $evidence): void
    {
        $this->new[self::key($account, $name)] = ['available' => $evidence->available, 'premium' => $evidence->premium,
            'terms' => $evidence->registrationTerms?->terms];
    }

    /** True when a registered name can transfer now, the refusal when it can't, null when it has to be asked. */
    public function transfer(string $account, string $name): true|TransferRestriction|null
    {
        $kept = $this->kept[self::key($account, $name, 'transfer')] ?? null;
        if (!is_array($kept)) { return null; }
        if ($kept['transferable']) { return true; }
        // An entry saved before the reason was kept has to be asked again.
        return isset($kept['reason']) ? new TransferRestriction($kept['reason'], $kept['retry_at'] === null ? null : new \DateTimeImmutable($kept['retry_at']),
            $kept['days'], $kept['locked']) : null;
    }

    public function keepTransfer(string $account, string $name, true|TransferRestriction $answer): void
    {
        $this->new[self::key($account, $name, 'transfer')] = $answer === true ? ['transferable' => true] : ['transferable' => false,
            'reason' => $answer->getMessage(), 'retry_at' => $answer->retryAt?->format(DATE_ATOM), 'days' => $answer->appliedDays, 'locked' => $answer->registrarLocked];
    }

    public function save(): void
    {
        if ($this->new === []) { return; }
        try { Cache::putMany($this->new, self::SECONDS); }
        catch (\Throwable $error) { self::failed($error); }
        $this->new = [];
    }

    /** A live answer differed, so the next search asks again. */
    public static function forget(string $account, string $name): void
    {
        try { Cache::forget(self::key($account, $name)); Cache::forget(self::key($account, $name, 'transfer')); }
        catch (\Throwable $error) { self::failed($error); }
    }

    private static function failed(\Throwable $error): void
    { Log::warning('Domains search answers not kept.', ['exception_class' => $error::class]); }

    private static function key(string $account, string $name, string $about = 'register'): string
    { return 'domains.search-answer:'.hash('sha256', json_encode([$account, $name, $about], JSON_THROW_ON_ERROR)); }
}
