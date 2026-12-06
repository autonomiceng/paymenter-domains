<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue;
use Paymenter\Extensions\Servers\Domains\Catalogue\Feed\OfferWork;

use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Services\{ HoldingObservationWork, OperationClaims, ReadFailure, RuntimeDiagnostics, StaffOperationReview};

/** One shared account rotation. No job or timer registration; composition owns its generation. */
final class OfferScheduler
{
    public function __construct(private readonly OfferWork $offers, private readonly HoldingObservationWork $holdings,
        private readonly Clock $clock, private readonly \Closure $current) {}
    public static function routed(): ?self { return CallerRouting::resolve(self::class); }
    public function enroll(int $server): void
    {
        OperationClaims::outside();
        DB::transaction(function () use ($server): void {
            \App\Models\Server::whereKey($server)->lockForUpdate()->firstOrFail();
            $a = Account::where('server_id', $server)->lockForUpdate()->sole(Account::AUTHORITY_COLUMNS);
            ($this->current)($server);
            // Enrollment only schedules the retained account; both turns validate its binding before work.
            DB::table('domains_observation_queues')->insertOrIgnore(['server_id' => $server, 'account_fingerprint' => $a->account_fingerprint]);
        });
    }
    public function sync(AccountBinding $b, RequestOrigin $origin = RequestOrigin::Interactive, ?int $expectedGeneration = null): void { $this->offers->sync($b, $origin, $expectedGeneration); }
    public function requestFacts(AccountBinding $b, string $tld): void { $this->offers->requestSoldFacts($b, $tld); }
    public function status(AccountBinding $b, ?string $tld = null): array { return $this->offers->status($b, $tld); }
    public function resume(int $id, string $reason, StaffOperationReview|\Paymenter\Extensions\Servers\Domains\Services\StaffSyncReview|null $review = null): void
    { $this->holdings->resume($id, $reason, $review, $this->current); }
    public function tick(int $accounts = 8): array
    {
        OperationClaims::outside(); ($this->current)();
        if ($accounts < 1 || $accounts > 32) { throw new \InvalidArgumentException('Invalid account batch.'); }
        // Discover missing holding enrollments.
        foreach (Account::whereNotIn('server_id', DB::table('domains_observation_queues')->select('server_id'))
            ->whereIn('server_id', \App\Models\Server::select('id'))->orderBy('server_id')->limit(8)->get(Account::AUTHORITY_COLUMNS) as $account) {
            (new RuntimeDiagnostics($this->clock))->attempt('enrollment', fn () => $this->enroll((int)$account->server_id), (int)$account->server_id);
        }
        $rows = DB::transaction(function () use ($accounts): array {
            \App\Models\Server::where('extension', 'Domains')->orderBy('id')->lockForUpdate()->get();
            Account::orderBy('server_id')->lockForUpdate()->get(Account::AUTHORITY_COLUMNS);
            ($this->current)(); $q = DB::table('domains_observation_queues');
            $rows = (clone $q)->orderBy('turn')->orderBy('server_id')->limit($accounts)->lockForUpdate()->get();
            $turn = (int)$q->max('turn');
            foreach ($rows as $r) { (clone $q)->where('id', $r->id)->update(['turn' => ++$turn]); }
            return $rows->all();
        });
        $out = [];
        foreach ($rows as $row) {
            try { $out[$row->server_id]['holding'] = $this->holdings->turn($row, $this->current); }
            catch (\Throwable $e) { $out[$row->server_id]['holding'] = ReadFailure::code($e); }
            try { $out[$row->server_id]['offer'] = $this->offers->accountTurn((int)$row->server_id); }
            catch (\Throwable $e) {
                (new RuntimeDiagnostics($this->clock))->attempt('publication', static fn () => throw $e, (int) $row->server_id);
                $out[$row->server_id]['offer'] = ReadFailure::code($e);
            }
        }
        return $out;
    }
}
