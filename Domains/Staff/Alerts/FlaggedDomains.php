<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Alerts;
use Illuminate\Support\Collection;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\{DomainResource, OperationResource};
use Paymenter\Extensions\Servers\Domains\Admin\Support\ListNote;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Presentation\RequestStatus;
use Paymenter\Extensions\Servers\Domains\Staff\Access\StaffGrants;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\{DomainNote, DomainQueries, StaffDomainInputs};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{Labels, OperationQueries, RequestFacts, TransferChecks};

/**
 * The domains staff must act on, for Reads::flaggedDomains(): what the menu counts on Domains and on Registrar requests, with one row
 * for a domain that is in both. It reads saved rows only and needs no signed-in staff.
 */
final class FlaggedDomains
{
    /** Something about this domain or its request. */
    public const DOMAIN = 'domain';
    /** Only its paid request waits for the account, so StaffNeeds has the row about it. */
    public const ACCOUNT_WAITS = 'account_waits';
    /** The registrar account it was registered with isn't connected. */
    public const ACCOUNT_MISSING = 'account_missing';

    /** @return list<array{id:int,domain:string,service:?int,server:int,cause:string,problems:list<array{what:string,why:?string}>,requests:list<int>,url:string}> */
    public static function read(): array
    {
        $off = OperationQueries::ordersOffAccounts();
        $requests = OperationQueries::status(OperationQueries::bound(Operation::query()), OperationResource::NEEDS_STAFF, $off)
            ->with('invoice:id,status,user_id,currency_code')->orderBy('id')->get()->groupBy('domain_id');
        $alerts = DomainQueries::alerting(Domain::query())->pluck('id')->flip();
        $ids = $alerts->keys()->merge($requests->keys())->unique()->sort()->values();
        if ($ids->isEmpty()) { return []; }
        $waiting = array_flip(StaffNeeds::counted()); $rows = [];
        foreach ($ids->chunk(200) as $some) {
            $page = Domain::whereKey($some->all())->with(['latestAcquisition' => static fn ($q) => $q->withAcquisitionStep()])->orderBy('id')->get();
            // The words for a held request ask several times whether it was sent, so its send history is read once for the page.
            Operation::loadAcquisitionAttempts($page->flatMap(static fn (Domain $d) => $requests->get($d->id, [])), sends: true);
            $inputs = StaffDomainInputs::for($page, $off); $notes = DomainNote::rows($page, $inputs);
            foreach ($page as $d) { $rows[] = self::row($d, $notes[$d->id], $inputs[$d->id], $requests->get($d->id, collect()), $alerts->has($d->id), $waiting, $off); }
        }
        return $rows;
    }

    /** @param Collection<int,Operation> $requests those of this domain that wait for staff */
    private static function row(Domain $d, array $facts, array $inputs, Collection $requests, bool $alert, array $waiting, array $off): array
    {
        $own = $requests->first(static fn (Operation $op): bool => !isset($waiting[$op->id]));
        // A problem is left out only when the row of a request listed here, or of its account, says the same.
        $domain = $alert ? DomainNote::problems($d, $facts, $inputs, static fn (?int $id): bool => $id !== null && (isset($waiting[$id]) || $requests->contains('id', $id))) : ['owner' => [], 'staff' => []];
        $waits = $own === null && $domain['staff'] === [];
        $cause = match (true) { $facts['account'] === null => self::ACCOUNT_MISSING, $waits => self::ACCOUNT_WAITS, default => self::DOMAIN };
        $op = $own ?? $requests->first();
        $says = array_map(self::note(...), [...$domain['owner'], ...$domain['staff']]);
        [$paid, $free] = ($waits ? $requests->take(1) : $requests->reject(static fn (Operation $op): bool => isset($waiting[$op->id])))
            ->each(static fn (Operation $op) => $op->setRelation('domain', $d))->partition(static fn (Operation $op): bool => in_array($op->action, ['register', 'transfer', 'renew'], true));
        // Most serious first: an order the customer paid for, then the domain itself, then a change to it.
        $says = [...$paid->map(static fn (Operation $op): array => self::request($op, $off)), ...$says, ...$free->map(static fn (Operation $op): array => self::request($op, $off))];
        return ['id' => (int) $d->id, 'domain' => $d->domain, 'service' => $d->service_id === null ? null : (int) $d->service_id, 'server' => (int) $d->server_id,
            'cause' => $cause, 'problems' => array_values(array_unique($says, SORT_REGULAR)), 'requests' => $requests->pluck('id')->all(),
            'url' => $alert || $op === null ? DomainResource::getUrl('view', ['record' => $d], panel: 'admin') : OperationResource::getUrl('view', ['record' => $op], panel: 'admin')];
    }

    /** "Refused: No longer available" is what happened and why. @return array{what:string,why:?string} */
    private static function note(string $note): array
    { [$what, $why] = explode(': ', $note, 2) + [1 => null]; return compact('what', 'why'); }

    /** @return array{what:string,why:?string} */
    private static function request(Operation $op, array $off): array
    {
        $action = Labels::action($op->action); $action = $action === 'Other' ? 'Registrar request' : $action;
        if (TransferChecks::delayedTransfer($op)) { return ['what' => "$action delayed", 'why' => null]; }
        $why = ListNote::clause(RequestFacts::reason($op, OperationQueries::ordersOff($op, $off), StaffGrants::none(), $off), (int) $op->id);
        return $why === null || $why === RequestStatus::UNCONFIRMED ? ['what' => $action.($why === null ? ' needs review' : ' not confirmed'), 'why' => null] : ['what' => "$action needs review", 'why' => $why];
    }
}
