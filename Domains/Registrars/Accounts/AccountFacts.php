<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Accounts;
use App\Models\Server;
use Illuminate\Database\Eloquent\{Builder, Collection};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory;
use Paymenter\Extensions\Servers\Domains\Support\AccountPageReads;
/** The rows the "may this account send" rules check, for every account at once, in two reads. It decides nothing: each rule
 * looks here instead of in the tables when it is given one. Only a page being built gets one. What saves or sends reads its own rows. */
final readonly class AccountFacts
{
    private const SETTINGS=[SettingsInventory::CREDENTIALS,SettingsInventory::VERIFIED_CREDENTIALS,SettingsInventory::LOCAL_ENROLLMENT,SettingsInventory::LIVE_ACTIVATION];
    public function __construct(public Collection $accounts,public Collection $servers) {}
    public static function page(): ?self {return AccountPageReads::shared(self::class,self::load(...));}
    private static function load(): self { return self::fromJoinedAccounts(self::accountsQuery()->get()); }

    public static function accountsQuery(): Builder
    {
        return Account::query()
            ->leftJoinSub(Server::query()->select('id', 'name', 'extension', 'enabled'), 'server', 'server.id', '=', 'domains_accounts.server_id')
            ->select('domains_accounts.*', 'server.id as found_server', 'server.name as server_name',
                'server.extension as server_extension', 'server.enabled as server_enabled');
    }

    /** Reuse joined account and server rows and load the approval settings in one batch. */
    public static function fromJoinedAccounts(Collection $accounts): self
    {
        $servers=Server::hydrate($accounts->whereNotNull('found_server')->map(static fn(Account $a):array=>
            ['id'=>$a->found_server,'extension'=>$a->server_extension,'enabled'=>$a->server_enabled])->values()->all());
        return new self($accounts,$servers->load(['settings'=>static fn($q)=>$q->whereIn('key',self::SETTINGS)]));
    }
    public function account(int $server): Account {return $this->accounts->where('server_id',$server)->sole();}
    /** The server with its settings loaded. */
    public function server(int $server): Server {return $this->servers->where('id',$server)->sole();}
}
