<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Settings;
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\Catalogue\CatalogueActivation;
use App\Models\{Role,Server,User};
use Illuminate\Support\Facades\{Crypt,DB};
use Paymenter\Extensions\Servers\Domains\Models\{Account,Price,SalesPolicy,Tld};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\ApiCallLimits;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffHoldingReview;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReason;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{CardFee, PricingRules, RestoreCost};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, LiveApproval, HistoryAcceptances, LiveActivation};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\NewAccountLimits;
/** Actor-bound, expiring, single-use review. Settings stay encrypted; audit contains safe state only. */
final class StaffSettingsReview
{
    public const KEY=SettingsInventory::STAFF_AUDIT;
    public const CHANGED='Settings changed. Reload this page.';
    public const HISTORY_LIMIT=50;
    /** Stands in for a server id for business-wide pricing. */
    public const ALL_ACCOUNTS=0;
    public const STAFF_REQUIRED='Current staff permissions required.';
    public const REGISTRAR_OFF='Registrar unavailable.';
    public const KEY_USED='Review key used.';
    public const ACTIONS=['registrar_privacy'=>'Edit WHOIS privacy','new_account_limits'=>'Edit staff review','price_freshness'=>'Edit registrar prices','call_limits'=>'Edit call limits','restore_cost'=>'Edit restore cost','late_renewal'=>'Change late renewal','activate'=>'Turn Registrar requests on','enom_answer'=>'Enter Enom’s answer','renewal_billing'=>'Edit auto-renew invoices','early_renewal'=>'Change early renewal','reminders'=>'Edit expiry reminder emails','unpaid_hold'=>'Edit unpaid orders','default_pricing'=>'Edit default pricing','card_fee'=>'Edit card fee','default_rule'=>'Edit default rule','override'=>'Save TLD override','remove_override'=>'Use default rule',

        'sales_setup'=>'Set up TLD sales','tld_settings'=>'Review TLD availability','seller'=>'Change registrar for new orders','publish'=>'Publish prices','import'=>'Sync TLD prices','acceptance'=>'Edit TLDs for sale','history'=>'Check Enom order history','configure'=>'Edit API credentials','probe'=>'Test connection','processing'=>'Turn Registrar requests on or off','sales'=>'Turn New sales on or off','delivery_review'=>'Review notification outcome','alert_review'=>'Review notification check'];
    private array $verified=[];private User $actor;
    private ?string $recordKey=null;
    private array $before=[];
    private array $input=[];
    /** Snapshot after this review's last synced TLD; null until one is written. */
    private ?string $synced=null;
    private ?\Closure $catalogueStamp=null;
    public function input(array $data): void
    { $this->input=array_intersect_key($data,array_flip(['age_days','limit_minor','hours','registration','renewal','management','operation_id','attempt_hash','outcome','case_reference','ending','endings','changes','rule','rule_changed','counts','rows','only','history_action','fee_percent','fee_fixed','retained_annual_retail','mode','markup','round_up','fixed_register','fixed_renew','fixed_transfer','seller','register','transfer','renew','enabled','min_years','max_years','accept','terms','registry','verified','timezone','lag','retention','issue_days','due_days','minutes','on','before','after'])); }
    /** Actual accepted intent changes, captured under the writer locks. */
    public function salesRows(array $rows, bool $defaultsChanged = false): void
    { $this->input['rows']=$rows; $this->input['changes']=array_fill_keys(array_keys($rows),true); $this->input['rule_changed']=$defaultsChanged; }
    public function __construct(public readonly int $actorId,public readonly int $serverId,public readonly ?int $tldId,
        public readonly string $action,private readonly string $ticket,public readonly string $reason,private readonly ?\Closure $current=null) {}
    /** Syncing prices, saving the TLDs for sale, nameserver template selection, testing the connection and the New sales switch ask no reason; the audit still records who, when and what. */
    public const NO_REASON=['registrar_privacy','import','acceptance','probe','sales'];
    /** Saving these publishes prices, so they also need the publish permission. */
    public const PUBLISHES=['override','remove_override','default_pricing'];
    /** Rights an action needs instead of its own. Staff who could edit the rule and the fee keep Default pricing, with no role changes. */
    public const NEEDS=['sales'=>['processing'],'sales_setup'=>['seller'],'default_pricing'=>['default_rule','card_fee'],'early_renewal'=>['renewal_billing'],'reminders'=>[]];
    public static function permission(string $action): string
    {if(!isset(self::ACTIONS[$action])){throw new \DomainException('Unknown settings action.');}return in_array($action,['call_limits','price_freshness','restore_cost','registrar_privacy'],true)?'admin.domains.settings.configure':'admin.domains.settings.'.$action;}
    public static function rights(string $action): array
    {return array_map(self::permission(...),self::NEEDS[$action]??[$action]);}
    /** Every Domains server, on or off. */
    private static function domainServers()
    {return Server::where('extension','Domains')->orderBy('id')->pluck('id');}
    public static function stamp(int $serverId,?int $tldId,bool $lock=false): string
    {
        return \Paymenter\Extensions\Servers\Domains\Catalogue\StaffCommands::stamp($serverId,$tldId);
    }

    /** What changes one account and no TLD: its login, its call limits, and requests on or off. */
    private const ACCOUNT_ONLY=['configure','probe','call_limits','processing'];
    /** Such an action is stamped by its account alone, so saving a default or publishing prices never refuses it, and it locks no TLD. Null for every other action. */
    private static function accountStamp(string $action,int $server): ?string
    {
        if(!in_array($action,self::ACCOUNT_ONLY,true)){return null;}
        $locked=static fn($q)=>DB::transactionLevel()>0?$q->lockForUpdate():$q;
        $account=$locked(Account::where('server_id',$server))->first(Account::AUTHORITY_COLUMNS);
        return 'account:'.hash('sha256',json_encode([CatalogueActivation::generation(),$locked(Server::whereKey($server)->toBase())->first(),
            $account===null?null:[array_diff_key($account->authorityStampAttributes(),['catalogue_defaults'=>true]),ApiCallLimits::forAccount($account)],
            $locked(self::serverSettings($server))->get()],JSON_THROW_ON_ERROR));
    }
    /** The server's saved settings without its history. */
    private static function serverSettings(int $server): \Illuminate\Database\Query\Builder
    {
        return DB::table('settings')->where('settingable_type',(new Server)->getMorphClass())->where('settingable_id',$server)
            ->where('key','!=',self::KEY)->whereRaw("`key` NOT LIKE ? ESCAPE '!'",[str_replace('_','!_',self::KEY).'.%'])->orderBy('id');
    }

    /** A site rule is stamped alone, so a save elsewhere never expires its form. Null for every other action. */
    public static function ruleStamp(string $action,bool $lock=false): ?string
    {
        if($action==='new_account_limits'){return NewAccountLimits::stamp($lock);}
        return isset(SiteRules::CHOICES[$action])?hash('sha256',json_encode([$action,BusinessSetting::row(SiteRules::CHOICES[$action],$lock)],JSON_THROW_ON_ERROR)):null;
    }
    public static function ticket(int $actor,int $server,?int $tld,string $action,string $stamp): string
    {return Crypt::encryptString(json_encode(['actor'=>$actor,'server'=>$server,'tld'=>$tld,'action'=>$action,'stamp'=>self::accountStamp($action,$server)??$stamp,'key'=>bin2hex(random_bytes(16)),'until'=>now()->getTimestamp()+900],JSON_THROW_ON_ERROR));}
    public function lockActor(): void
    {
        $u=User::whereKey($this->actorId)->lockForUpdate()->firstOrFail();
        $role=$u->role_id?Role::whereKey($u->role_id)->lockForUpdate()->first():null;$u->setRelation('role',$role);
        $this->actor=$u;$this->requireRights('admin.domains.view','admin.domains.manage-policy',...self::rights($this->action),...($this->action==='restore_cost'?['admin.domains.costs']:[]),...(in_array($this->action,self::PUBLISHES,true)?[self::permission('publish')]:[]));
        if(!in_array($this->action,self::NO_REASON,true)){StaffReason::require($this->reason);}
    }
    /** Rights of the actor this review locked. */
    public function requireRights(string ...$rights): void
    {foreach($rights as $p){if(!$this->actor->hasPermission($p)){throw new \DomainException(self::STAFF_REQUIRED);}}}
    /** Canonical shared mutex: all servers, then accounts, policies, TLDs, prices, settings. */
    public function lockAccounts(): void
    {
        $ids=self::domainServers()->when($this->serverId!==self::ALL_ACCOUNTS,fn($all)=>$all->push($this->serverId))->unique()->sort()->values();
        Server::whereIn('id',$ids)->orderBy('id')->lockForUpdate()->get();
        Account::whereIn('server_id',$ids)->orderBy('server_id')->lockForUpdate()->get();
    }
    public function check(bool $inFlight=false,?\Closure $catalogueStamp=null,bool $consume=true): void
    {
        if(DB::transactionLevel()!==1){throw new \LogicException('Outer staff transaction required.');}
        if($catalogueStamp===null){if($this->current!==null){($this->current)();}else{
            CatalogueActivation::active(CatalogueActivation::generation());
        }}
        $this->catalogueStamp=$catalogueStamp;
        if($this->serverId===self::ALL_ACCOUNTS){if(self::domainServers()->isEmpty()){throw new \DomainException(self::REGISTRAR_OFF);}}
        elseif($catalogueStamp===null){$this->lockOne();}
        else{$server=Server::whereKey($this->serverId)->lockForUpdate()->firstOrFail();if($server->extension!=='Domains'||!$server->enabled){throw new \DomainException(self::REGISTRAR_OFF);}}
        if($catalogueStamp===null){
        if($this->tldId&&!Tld::where(['id'=>$this->tldId,'server_id'=>$this->serverId])->lockForUpdate()->first()){throw new \DomainException('TLD account changed.');}
        }
        $t=StaffHoldingReview::open($this->ticket,
            ['actor'=>$this->actorId,'server'=>$this->serverId,'tld'=>$this->tldId,'action'=>$this->action],now()->getTimestamp())??throw new \DomainException(self::CHANGED);
        if(!hash_equals($this->synced??$t['stamp'],self::ruleStamp($this->action,true)??($catalogueStamp!==null?$catalogueStamp():$this->stampNow()))){throw new \DomainException(self::CHANGED);}
        $used=self::used($t['key'],true);
        if($inFlight&&(!$used||$this->verified!==$t)){throw new \DomainException('Verified in-flight review required.');}
        if($used&&!$inFlight){throw new \DomainException(self::KEY_USED);}
        if(!$consume){return;}
        $this->recordKey=$used?null:hash('sha256',$t['key']);
        $this->verified=$t;$this->before=$catalogueStamp!==null&&$this->action!=='default_pricing'?['snapshot'=>$catalogueStamp()]:$this->state($this->serverId,$this->tldId);
    }
    public static function used(string $key,bool $lock=false):bool
    {return Audit::used(hash('sha256',$key),$lock);}
    /** The stamp of what this review covers, as saved now. */
    private function stampNow(): string { return self::accountStamp($this->action,$this->serverId)??self::stamp($this->serverId,$this->tldId,true); }
    /** One account's rows, in mutex order. */
    private function lockOne(): void
    {
        $server=Server::whereKey($this->serverId)->lockForUpdate()->firstOrFail();if($server->extension!=='Domains'||!$server->enabled){throw new \DomainException(self::REGISTRAR_OFF);}
        if(in_array($this->action,self::ACCOUNT_ONLY,true)){return;}
        $endings=Tld::where('server_id',$this->serverId)->when($this->tldId,fn($q)=>$q->whereKey($this->tldId))->orderBy('id')->lockForUpdate()->pluck('tld');
        SalesPolicy::whereIn('tld',$endings)->orderBy('id')->lockForUpdate()->get();
        Tld::where('server_id',$this->serverId)->when($this->tldId,fn($q)=>$q->whereKey($this->tldId))->orderBy('id')->lockForUpdate()->get();
        Price::where('server_id',$this->serverId)->when($this->tldId,fn($q)=>$q->whereIn('tld',$endings))->orderBy('id')->lockForUpdate()->get();
        self::serverSettings($this->serverId)->lockForUpdate()->get();
    }
    /** Independent recent windows: bulk syncs cannot evict staff saves. Never replay authority. Time and actor are the event row's own, so an entry that can't be read has them too. */
    public static function historyRows(Server $s,bool $lock=false): array
    {
        $rows=self::historyWindow(0,'staff_settings',$lock)+self::historyWindow((int)$s->id,'staff_settings',$lock)+self::historyWindow((int)$s->id,'catalogue_sync',$lock);
        // Saves in the same second keep their write order.
        uksort($rows,static fn(int $a,int $b)=>[$rows[$a]['at'],$a]<=>[$rows[$b]['at'],$b]);
        return array_values($rows);
    }
    private static function historyWindow(int $server,string $family,bool $lock): array
    {
        return Audit::rows('server',$server,$family,self::HISTORY_LIMIT,$lock)->reverse()
            ->mapWithKeys(static fn($r)=>[(int)$r->id=>['at'=>$r->occurred_at.' UTC','actor_id'=>$r->actor_id]+rescue(static fn()=>Audit::details($r),['unreadable'=>true],false)+['action'=>'','phase'=>'','input'=>[]]])->all();
    }
    /** @param array<int,Tld> $sellerTlds Source and destination rows keyed by TLD id. */
    public function record(string $phase='completed',?array $outcome=null,array $outgoing=[],array $sellerTlds=[]): void
    {
        if(!$this->verified||DB::transactionLevel()!==1){throw new \LogicException('Locked review required.');}
        $entry=['key'=>$this->verified['key'],'actor_id'=>$this->actorId,'at'=>now()->utc()->format(DATE_ATOM),'action'=>self::ACTIONS[$this->action],
            'reason'=>$this->reason,'phase'=>$phase,...($outcome===null?[]:['outcome'=>$outcome]),'input'=>$this->input,'tld_id'=>$this->tldId,'before'=>$this->before,'after'=>$this->catalogueStamp!==null&&$this->action!=='default_pricing'?['snapshot'=>($this->catalogueStamp)()]:$this->state($this->serverId,$this->tldId)];
        // History is read per account, so a business-wide change is written to each one, disabled accounts too.
        foreach($this->serverId===self::ALL_ACCOUNTS?self::domainServers():[$this->serverId] as $id){self::append(Server::whereKey($id)->lockForUpdate()->firstOrFail(),$entry,$this->recordKey);$this->recordKey=null;}
        foreach ($sellerTlds as $tld) {
            if ($this->action !== 'seller') { throw new \LogicException('Registrar change review required.'); }
            if ((int) $tld->id === $this->tldId) { continue; }
            self::append(Server::whereKey($tld->server_id)->lockForUpdate()->firstOrFail(), [...$entry, 'tld_id' => (int) $tld->id]);
        }
        foreach ($outgoing as $server => $endings) {
            if (!in_array($this->action, ['sales', 'sales_setup'], true)) { throw new \LogicException('Seller switch review required.'); }
            $changes = array_intersect_key($this->input['rows'], array_flip($endings));
            self::append(Server::whereKey($server)->lockForUpdate()->firstOrFail(),
                [...$entry, 'input' => ['rows' => $changes], 'outcome' => ['rows' => $endings]]);
        }
        // One sync writes TLD after TLD under one review: the next TLD checks against this run's own last write.
        if($phase==='catalogue_imported'){$this->synced=self::stamp($this->serverId,$this->tldId,true);}
    }
    /** Caller holds the server/account mutex; audit and the local change commit together. */
    public static function append(Server $s,array $entry,?string $eventKey=null): void
    {
        if(DB::transactionLevel()!==1){throw new \LogicException('Outer audit transaction required.');}
        $sync=in_array($entry['action'],['catalogue_feed','catalogue_facts','catalogue_republish','catalogue_sync'],true)||($entry['phase']??null)==='catalogue_imported';
        Audit::append((int)$s->id,$sync?'catalogue_sync':'staff_settings',$entry,$eventKey);
    }
    private function state(int $server,?int $tld): array
    {
        if($server===self::ALL_ACCOUNTS){
            if($this->action==='new_account_limits'){return ['limits'=>NewAccountLimits::read()];}
            if(isset(SiteRules::CHOICES[$this->action])){return [$this->action=>SiteRules::read($this->action)];}
            try{$rule=(new PricingRules)->defaultRule(true);}catch(\Throwable){$rule='unavailable';}
            try{$fee=CardFee::read(true);}catch(\Throwable){$fee='unavailable';}
            return ['scope'=>'all_accounts','rule'=>$rule,'card_fee'=>$fee,'snapshot'=>self::stamp($server,null,true)];
        }
        $a=Account::where('server_id',$server)->lockForUpdate()->first();$t=$tld?Tld::whereKey($tld)->lockForUpdate()->first():null;
        $rules=new PricingRules;
        try{$rule=$t?$rules->rule($t,true):$rules->defaultRule(true);}catch(\Throwable){$rule='unavailable';}
        $live=null;
        if($a?->environment==='live'){
            try{$b=AccountBindings::binding($a);$live=['current'=>LiveApproval::current($b),'login'=>LiveActivation::approvedLogin($server)];}
            catch(\Throwable){$live='unavailable';}
        }
        return ['server_id'=>$server,'binding'=>$a?->account_fingerprint,'processing'=>$a?->processing_enabled,'sales'=>$a?->sales_enabled,'tld_id'=>$tld,
            'rule'=>$rule,'offer'=>$t?['revision'=>$t->catalogue_revision,'intent'=>$t->catalogue_intent]:null,
            'history'=>array_map(function($action)use($a){try{$b=$a?AccountBindings::binding($a):null;$v=$b?HistoryAcceptances::load($b,$action):null;
                // Built-in TEST values are not a saved setting, so the review names them as built in.
                return $v?['timezone'=>$v->timezone,'lag'=>$v->lagSeconds,'retention'=>$v->retentionSeconds,'vocabulary'=>$v->vocabulary,...(HistoryAcceptances::builtIn($b,$action)?['source'=>'built_in']:[])]:null;}catch(\Throwable){return 'unavailable';}},[\Paymenter\Extensions\Servers\Domains\Data\Action::Register,\Paymenter\Extensions\Servers\Domains\Data\Action::Renew,\Paymenter\Extensions\Servers\Domains\Data\Action::Transfer]),
            'sellers'=>SalesPolicy::when($t,fn($q)=>$q->where('tld',$t->tld))->limit($t?1:0)->lockForUpdate()->get()->map(fn($p)=>['tld'=>$p->tld,'server'=>$p->server_id,'revision'=>$p->revision,'register'=>$p->register_enabled,'transfer'=>$p->transfer_enabled])->all(),
            'prices'=>Price::where('server_id',$server)->when($t,fn($q)=>$q->where('tld',$t->tld))->orderBy('id')->limit($t?12:0)->lockForUpdate()->get()->map(fn($p)=>['id'=>$p->id,'revision'=>$p->revision,'hold'=>$p->hold_reason])->all(),
            ...($this->action==='call_limits'?['call_limits'=>$a?ApiCallLimits::forAccount($a):null]:[]),
            ...($this->action==='restore_cost'?['restore_cost'=>RestoreCost::read($server)]:[]),
            'live_activation'=>$live,
            'snapshot'=>$this->stampNow()];
    }
    /** Outcome audit grants no authority; retain it even if permissions or the saved state changed during I/O. */
    public function finish(string $phase,?array $outcome=null): void
    {DB::transaction(function()use($phase,$outcome){$this->lockAccounts();$this->record($phase,$outcome);});}
    public function local(\Closure $write,string $phase='completed'): mixed
    {
        if(DB::transactionLevel()!==0){throw new \LogicException('Staff review owns its transaction.');}
        return DB::transaction(function()use($write,$phase){$this->lockActor();
            // Template edits lock the profile before its account settings; keep the same order before stamp().
            $this->lockAccounts();$this->check();
            $v=$write();$this->record($phase);return $v;
        });
    }
}
