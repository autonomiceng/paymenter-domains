<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Alerts;
use App\Models\Server;
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Work\BalanceRetries;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts;
use Paymenter\Extensions\Servers\Domains\Renewal\RenewalCode;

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
    /** A shorter outage ends without anyone, and the account's bell uses the same hour. */
    private const SILENT_AFTER = 3600;
    private const FUNDS_CODES = [...BalanceRetries::BALANCE_CODES, RenewalCode::Balance->value];
    /** Held only because the account would not take it, or its requests were off (processing). Any other held request waits for its own review. */
    private const ACCOUNT_CODES = ['processing', BalanceRetries::ACCEPTANCE_CODE, ...BalanceRetries::READ_CODES];

    /** @return list<array{code:string,key:string,server:int,account:string,registrar:string,count:int,since:?int,url:string}> */
    public static function read(): array
    {
        $now = app(Clock::class)->now()->getTimestamp(); $rows = [];
        $accounts = Account::query()->orderBy('server_id')->get();
        $names = Server::whereIn('id', $accounts->pluck('server_id'))->pluck('name', 'id');
        $waiting = self::waiting();
        foreach ($accounts as $account) {
            $server = (int) $account->server_id;
            [$funds, $other] = $waiting[$server."\0".$account->account_fingerprint] ?? [0, 0];
            $row = static fn (string $code, int $count, ?int $since = null): array => ['code' => $code, 'key' => $code.':'.$server, 'server' => $server,
                'account' => (string) ($names[$server] ?? ''), 'registrar' => Accounts::displayName((string) $account->registrar_key) ?? 'the registrar',
                'count' => $count, 'since' => $since, 'url' => route(BalanceRetries::ACCOUNT_PAGE, ['account' => $server])];
            // One cause stops every request of the account, so only the first is named: the next one shows once it is fixed.
            $stopped = $funds + $other > 0 ? self::stopped($account, $now) : null;
            if ($stopped !== null) { $rows[] = $row($stopped[0], $funds + $other, $stopped[1]); }
            elseif ($funds > 0) { $rows[] = $row(self::FUNDS, $funds); }
            elseif (Audit::rows('account', (int) $account->id, null, 1)->contains(static fn ($notice) => in_array($notice->kind, ['notice_open', 'notice_accepted'], true))) {
                $rows[] = $row(self::LOW_BALANCE, 0);
            }
        }
        return $rows;
    }

    /** @return ?array{string,?int} why this account sends nothing, and since when if that was saved */
    private static function stopped(Account $account, int $now): ?array
    {
        $server = (int) $account->server_id;
        if (AccountReadBudget::loginRefused($server) !== null) { return [self::LOGIN_REFUSED, AccountReadBudget::lastRefused($server)]; }
        $down = AccountReadBudget::down($server);
        if ($down !== null && $now - $down['since'] >= self::SILENT_AFTER) { return [self::SILENT, $down['since']]; }
        return $account->processing_enabled ? null : [self::REQUESTS_OFF, null];
    }

    /** Paid, unsent requests of every account in one read. @return array<string,array{int,int}> waiting for funds, and for the account to send */
    private static function waiting(): array
    {
        $waiting = [];
        $counts = Operation::query()->toBase()->where('funding_basis', 'paid_invoice')
            ->where(static fn ($q) => $q->where('state', 'queued')
                ->orWhere(static fn ($q) => $q->where('state', 'held')->whereIn('safe_code', [...self::FUNDS_CODES, ...self::ACCOUNT_CODES])))
            ->groupBy('server_id', 'account_fingerprint', 'safe_code')
            ->selectRaw('server_id, account_fingerprint, safe_code, count(*) as requests')->get();
        foreach ($counts as $count) {
            $key = $count->server_id."\0".$count->account_fingerprint; $waiting[$key] ??= [0, 0];
            $waiting[$key][in_array($count->safe_code, self::FUNDS_CODES, true) ? 0 : 1] += (int) $count->requests;
        }
        return $waiting;
    }
}
