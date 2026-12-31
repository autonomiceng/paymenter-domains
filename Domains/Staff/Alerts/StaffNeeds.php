<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Alerts;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\Environment;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Work\BalanceRetries;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountFacts, RegistrarBalances};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts;
use Paymenter\Extensions\Servers\Domains\Renewal\RenewalCode;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts;

/**
 * What staff must do now about a registrar account, for Reads::needsStaff(). A row is there while its problem lasts and gone
 * after it, so the reader needs no event for either. It reads saved rows only, and one count covers every request of an account.
 */
final class StaffNeeds
{
    /** Paid requests that wait for money at the registrar. They go out by themselves once it is there. */
    public const FUNDS = 'registrar_funds';
    /** Paid requests wait because staff, or a missing approval, turned Registrar requests off. */
    public const REQUESTS_OFF = 'requests_off';
    /** Paid requests wait because the registrar has not answered for an hour. They go out once it answers. */
    public const SILENT = 'registrar_silent';
    /** Paid requests wait because the registrar refuses the saved login or this server's address. */
    public const LOGIN_REFUSED = 'login_refused';
    /** The last balance read is below the renewals of the next 30 days. Nothing waits yet. */
    public const LOW_BALANCE = 'low_balance';
    /** Search has used its share of the account's calls for the day, so visitors can't look for a new domain there. */
    public const SEARCH_PAUSED = 'search_paused';
    /** A shorter outage ends without anyone, and the account's bell uses the same hour. */
    private const SILENT_AFTER = 3600;
    private const FUNDS_CODES = [...BalanceRetries::BALANCE_CODES, RenewalCode::Balance->value];
    /** Held only because the account would not take it, or its requests were off (processing). Any other held request waits for its own review. */
    private const ACCOUNT_CODES = ['processing', BalanceRetries::ACCEPTANCE_CODE, ...BalanceRetries::READ_CODES];

    /** @return list<array{code:string,key:string,server:int,account:string,registrar:string,count:int,since:?int,url:string}> */
    public static function read(): array
    {
        return [...self::requests(), ...self::searches()];
    }

    private static function row(Account $account, string $code, int $count, ?int $since = null, string $place = ''): array
    {
        $server = (int) $account->server_id;
        return ['code' => $code, 'key' => $code.':'.$server, 'server' => $server, 'account' => (string) ($account->server_name ?? ''),
            'registrar' => Accounts::displayName((string) $account->registrar_key) ?? 'the registrar', 'count' => $count, 'since' => $since,
            'url' => route(BalanceRetries::ACCOUNT_PAGE, ['account' => $server]).$place];
    }

    /** The accounts whose calls of the day stopped search. Each has its own limits and count to read, so a page's request count leaves them out. */
    private static function searches(): array
    {
        return AccountFacts::accountsQuery()->orderBy('domains_accounts.server_id')->get()
            ->filter(static fn (Account $account): bool => RegistrarBalances::search($account)['paused'] ?? false)
            ->map(static fn (Account $account): array => self::row($account, self::SEARCH_PAUSED, 0, place: RegistrarFacts::CALLS_ROW))->values()->all();
    }

    /** What stops an account's paid requests, or its low balance: one row for each account, two reads for all of them. */
    public static function requests(): array
    {
        $now = app(Clock::class)->now()->getTimestamp(); $rows = [];
        $accounts = AccountFacts::accountsQuery()
            ->leftJoin('domains_read_budgets as budget', 'budget.server_id', '=', 'domains_accounts.server_id')
            ->addSelect('budget.login_refused', 'budget.login_refused_at', 'budget.down_since', 'budget.down_until')
            ->selectSub(DB::table(Audit::TABLE)->select('kind')->where('subject_type', 'account')
                ->whereColumn('subject_id', 'domains_accounts.id')->where('kind', 'not like', 'cold:%')
                ->orderByDesc('id')->limit(1), 'balance_notice')
            ->orderBy('domains_accounts.server_id')->get();
        $waiting = self::waiting();
        $facts = static function () use ($accounts): AccountFacts {
            static $read = null;
            return $read ??= AccountFacts::fromJoinedAccounts($accounts);
        };
        foreach ($accounts as $account) {
            $server = (int) $account->server_id;
            [$funds, $other] = $waiting[$server."\0".$account->account_fingerprint] ?? [0, 0];
            $row = static fn (string $code, int $count, ?int $since = null): array => self::row($account, $code, $count, $since);
            // One cause stops every request of the account, so only the first is named: the next one shows once it is fixed.
            $stopped = $funds + $other > 0 ? self::stopped($account, $now, $facts) : null;
            if ($stopped !== null) { $rows[] = $row($stopped[0], $funds + $other, $stopped[1]); }
            elseif ($funds > 0) { $rows[] = $row(self::FUNDS, $funds); }
            elseif (in_array($account->balance_notice, ['notice_open', 'notice_accepted'], true)) {
                $rows[] = $row(self::LOW_BALANCE, 0);
            }
        }
        return $rows;
    }

    /** @return ?array{string,?int} why this account sends nothing, and since when if that was saved */
    private static function stopped(Account $account, int $now, \Closure $facts): ?array
    {
        if ($account->login_refused !== null) {
            return [self::LOGIN_REFUSED, $account->login_refused_at === null ? null : (int) $account->login_refused_at];
        }
        $since = (int) $account->down_since;
        if ((int) $account->down_until > 0 && $now - $since >= self::SILENT_AFTER) { return [self::SILENT, $since]; }
        $saved = (bool) $account->getRawOriginal('processing_enabled');
        $approval = $saved && $account->environment === Environment::Live->value ? $facts() : null;
        return Accounts::sends($account, $saved, $approval) ? null : [self::REQUESTS_OFF, null];
    }

    /** Paid, unsent requests of every account in one read. @return array<string,array{int,int}> waiting for funds, and for the account to send */
    private static function waiting(): array
    {
        $waiting = [];
        $counts = self::paid()->groupBy('server_id', 'account_fingerprint', 'safe_code')
            ->selectRaw('server_id, account_fingerprint, safe_code, count(*) as requests')->get();
        foreach ($counts as $count) {
            $key = $count->server_id."\0".$count->account_fingerprint; $waiting[$key] ??= [0, 0];
            $waiting[$key][in_array($count->safe_code, self::FUNDS_CODES, true) ? 0 : 1] += (int) $count->requests;
        }
        return $waiting;
    }

    private static function paid(): Builder
    {
        return Operation::query()->toBase()->where('funding_basis', 'paid_invoice')
            ->where(static fn ($q) => $q->where('state', 'queued')
                // A renewal keeps its waiting state after payment until a worker takes it.
                ->orWhere(static fn ($q) => $q->where('action', 'renew')->where('state', 'waiting')
                    ->whereExists(static fn ($q) => $q->selectRaw('1')->from('invoices')->whereColumn('invoices.id', 'domains_operations.invoice_id')->where('invoices.status', 'paid')))
                ->orWhere(static fn ($q) => $q->where('state', 'held')->whereIn('safe_code', [...self::FUNDS_CODES, ...self::ACCOUNT_CODES])));
    }

    /** The requests that a row of read() counts, so nobody has to look at each of them. @return list<int> */
    public static function counted(): array
    {
        $rows = array_filter(self::requests(), static fn (array $row): bool => $row['count'] > 0);
        if (!$rows) { return []; }
        return self::paid()->where(static function ($q) use ($rows): void {
            foreach ($rows as $row) {
                $q->orWhere(static fn ($q) => $q->where('server_id', $row['server'])->when($row['code'] === self::FUNDS, static fn ($q) => $q->whereIn('safe_code', self::FUNDS_CODES)));
            }
        })->pluck('id')->map(intval(...))->all();
    }
}
