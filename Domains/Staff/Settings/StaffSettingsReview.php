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
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalBillingSettings;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{EnomLateRenewal, EnomTestRenewal, EnomTestTransfer};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\ApiCallLimits;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReason;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{CardFee, PricingRules, RestoreCost};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, EnomLiveActivation, HistoryAcceptances};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\UnpaidHoldSetting;
/** Actor-bound, expiring, single-use review. Settings stay encrypted; audit contains safe state only. */
final class StaffSettingsReview
{
    public const KEY=SettingsInventory::STAFF_AUDIT;
    public const CHANGED='Settings changed. Reload this page.';
    public const INVALID_KEY='Invalid review key.';
    public const HISTORY_LIMIT=50;
    /** Stands in for a server id for business-wide pricing. */
    public const ALL_ACCOUNTS=0;
    public const STAFF_REQUIRED='Current staff permissions required.';
    public const REGISTRAR_OFF='Registrar unavailable.';
    public const KEY_USED='Review key used.';
    public const ACTIONS=['new_account_limits'=>'Edit new account limits','price_freshness'=>'Edit price freshness','call_limits'=>'Edit call limits','restore_cost'=>'Edit restore cost','late_renewal'=>'Change late renewal','activate'=>'Activate live sales','enom_answer'=>'Enter Enom’s answer','live_transfer'=>'Change live transfers','live_management'=>'Change live DNS, nameservers and contacts','live_renewal'=>'Change live renewals','test_management'=>'Change test DNS, nameservers and contacts','dns_tools'=>'Turn DNS tools on or off','test_renewal'=>'Change test renewals','test_transfer'=>'Change test transfers','renewal_billing'=>'Edit renewal schedule','unpaid_hold'=>'Edit unpaid hold','default_pricing'=>'Edit default pricing','card_fee'=>'Edit card fee','default_rule'=>'Edit default rule','override'=>'Save TLD override','remove_override'=>'Use default rule',

        'sales_setup'=>'Set up TLD sales','tld_settings'=>'Review TLD availability','seller'=>'Change registrar for new orders','publish'=>'Publish prices','import'=>'Sync TLD prices','acceptance'=>'Edit what you sell','history'=>'Check Enom order history','enroll_sandbox'=>'Connect NameSilo test account','configure'=>'Edit API credentials','probe'=>'Test connection','processing'=>'Turn Orders on or off','delivery_review'=>'Review notification outcome','alert_review'=>'Review notification check'];
    private array $verified=[];
    private ?string $recordKey=null;
    private bool $activating=false;
    private array $before=[];
    private array $input=[];
    /** Snapshot after this review's last synced TLD; null until one is written. */
    private ?string $synced=null;
    private ?\Closure $catalogueStamp=null;
    public function input(array $data): void
    { $this->input=array_intersect_key($data,array_flip(['age_days','limit_minor','hours','registration','renewal','management','operation_id','attempt_hash','outcome','case_reference','ending','endings','changes','rule','rule_changed','counts','rows','only','history_action','fee_percent','fee_fixed','retained_annual_retail','mode','markup','round_up','fixed_register','fixed_renew','fixed_transfer','seller','register','transfer','renew','enabled','min_years','max_years','accept','terms','registry','verified','timezone','lag','retention','scheduled','manual','issue_days','due_days'])); }
    /** Actual accepted intent changes, captured under the writer locks. */
    public function salesRows(array $rows, bool $defaultsChanged = false): void
    { $this->input['rows']=$rows; $this->input['changes']=array_fill_keys(array_keys($rows),true); $this->input['rule_changed']=$defaultsChanged; }
    public function __construct(public readonly int $actorId,public readonly int $serverId,public readonly ?int $tldId,
        public readonly string $action,private readonly string $ticket,public readonly string $reason,private readonly ?\Closure $current=null) {}
    /** Syncing prices, saving what you sell, DNS template selection and testing the connection ask no reason; the audit still records who, when and what. */
    public const NO_REASON=['import','acceptance','probe'];
    /** Saving these publishes prices, so they also need the publish permission. */
    public const PUBLISHES=['override','remove_override','default_pricing'];
    /** Rights an action needs instead of its own. Staff who could edit the rule and the fee keep Default pricing, with no role changes. */
    public const NEEDS=['sales_setup'=>['seller'],'default_pricing'=>['default_rule','card_fee']];
    public static function permission(string $action): string
    {if(!isset(self::ACTIONS[$action])){throw new \DomainException('Unknown settings action.');}return in_array($action,['call_limits','price_freshness','restore_cost'],true)?'admin.domains.settings.configure':'admin.domains.settings.'.$action;}
    public static function rights(string $action): array
    {return array_map(self::permission(...),self::NEEDS[$action]??[$action]);}
    /** Every Domains server, on or off. */
    private static function domainServers()
    {return Server::where('extension','Domains')->orderBy('id')->pluck('id');}
    public static function stamp(int $serverId,?int $tldId,bool $lock=false): string
    {
        return \Paymenter\Extensions\Servers\Domains\Catalogue\StaffCommands::stamp($serverId,$tldId);
    }

    public static function ticket(int $actor,int $server,?int $tld,string $action,string $stamp): string
    {return Crypt::encryptString(json_encode(['actor'=>$actor,'server'=>$server,'tld'=>$tld,'action'=>$action,'stamp'=>$stamp,'ready'=>$action==='activate'?EnomLiveActivation::stamp(Account::where('server_id',$server)->sole(),true):null,'key'=>bin2hex(random_bytes(16)),'until'=>now()->getTimestamp()+900],JSON_THROW_ON_ERROR));}
    public function lockActor(): void
    {
        $u=User::whereKey($this->actorId)->lockForUpdate()->firstOrFail();
        $role=$u->role_id?Role::whereKey($u->role_id)->lockForUpdate()->first():null;$u->setRelation('role',$role);
        foreach(['admin.domains.view','admin.domains.manage-policy',...self::rights($this->action),...(in_array($this->action,['activate','restore_cost'],true)?['admin.domains.costs']:[]),...(in_array($this->action,self::PUBLISHES,true)?[self::permission('publish')]:[])] as $p){
            if(!$u->hasPermission($p)){throw new \DomainException(self::STAFF_REQUIRED);}}
        if(!in_array($this->action,self::NO_REASON,true)){StaffReason::require($this->reason);}
    }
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
        try{$t=json_decode(Crypt::decryptString($this->ticket),true,8,JSON_THROW_ON_ERROR);}catch(\Throwable){throw new \DomainException(self::INVALID_KEY);}
        if(($t['actor']??null)!==$this->actorId||($t['server']??null)!==$this->serverId||($t['tld']??null)!==$this->tldId||($t['action']??null)!==$this->action
            ||!is_int($t['until']??null)||$t['until']<=now()->getTimestamp()||!is_string($t['key']??null)||!preg_match('/^[a-f0-9]{32}$/D',$t['key'])||!is_string($t['stamp']??null)
            ||($this->action==='activate'&&EnomLiveActivation::enabling(Account::where('server_id',$this->serverId)->sole(),$this->input)&&($t['ready']??null)!==EnomLiveActivation::stamp(Account::where('server_id',$this->serverId)->sole(),true))
            ||!hash_equals($this->synced??$t['stamp'],($this->action==='new_account_limits'?\Paymenter\Extensions\Servers\Domains\Registration\Checkout\NewAccountLimits::stamp(true):($catalogueStamp!==null?$catalogueStamp():self::stamp($this->serverId,$this->tldId,true))))){throw new \DomainException(self::CHANGED);}
        $used=self::used($t['key'],true);
        if($inFlight&&(!$used||$this->verified!==$t)){throw new \DomainException('Verified in-flight review required.');}
        if($used&&!$inFlight){throw new \DomainException(self::KEY_USED);}
        if(!$consume){return;}
        $this->recordKey=$used?null:hash('sha256',$t['key']);
        $this->verified=$t;$this->before=$catalogueStamp!==null&&$this->action!=='default_pricing'?['snapshot'=>$catalogueStamp()]:$this->state($this->serverId,$this->tldId);
    }
    public static function used(string $key,bool $lock=false):bool
    {return Audit::used(hash('sha256',$key),$lock);}
    /** One account's rows, in mutex order. */
    private function lockOne(): void
    {
        $server=Server::whereKey($this->serverId)->lockForUpdate()->firstOrFail();if($server->extension!=='Domains'||!$server->enabled){throw new \DomainException(self::REGISTRAR_OFF);}
        $endings=Tld::where('server_id',$this->serverId)->when($this->tldId,fn($q)=>$q->whereKey($this->tldId))->orderBy('id')->lockForUpdate()->pluck('tld');
        SalesPolicy::whereIn('tld',$endings)->orderBy('id')->lockForUpdate()->get();
        Tld::where('server_id',$this->serverId)->when($this->tldId,fn($q)=>$q->whereKey($this->tldId))->orderBy('id')->lockForUpdate()->get();
        Price::where('server_id',$this->serverId)->when($this->tldId,fn($q)=>$q->whereIn('tld',$endings))->orderBy('id')->lockForUpdate()->get();
        DB::table('settings')->where('settingable_type',$server->getMorphClass())->where('settingable_id',$this->serverId)
            ->where('key','!=',self::KEY)->whereRaw("`key` NOT LIKE ? ESCAPE '!'",[str_replace('_','!_',self::KEY).'.%'])->whereRaw("`key` NOT LIKE ? ESCAPE '!'",[str_replace('_','!_',SettingsInventory::REMINDER_AUDIT).'.%'])->orderBy('id')->lockForUpdate()->get();
    }
    /** Independent recent windows: bulk syncs cannot evict staff saves. Never replay authority. */
    public static function historyRows(Server $s,bool $lock=false): array
    {
        $rows=Audit::recentById(0,'staff_settings',self::HISTORY_LIMIT,$lock)+self::historyWindow($s,'staff_settings',$lock)+self::historyWindow($s,'catalogue_sync',$lock);
        // Saves in the same second keep their write order.
        uksort($rows,static fn(int $a,int $b)=>[strtotime($rows[$a]['at']),$a]<=>[strtotime($rows[$b]['at']),$b]);
        return array_values($rows);
    }
    private static function historyWindow(Server $s,string $family,bool $lock): array
    {
        return Audit::recentById((int)$s->id,$family,self::HISTORY_LIMIT,$lock);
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
            if ($this->action !== 'sales_setup') { throw new \LogicException('Seller switch review required.'); }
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
            if($this->action==='new_account_limits'){return ['limits'=>\Paymenter\Extensions\Servers\Domains\Registration\Checkout\NewAccountLimits::read()];}
            try{$rule=(new PricingRules)->defaultRule(true);}catch(\Throwable){$rule='unavailable';}
            try{$fee=CardFee::read(true);}catch(\Throwable){$fee='unavailable';}
            return ['scope'=>'all_accounts','rule'=>$rule,'card_fee'=>$fee,'snapshot'=>self::stamp($server,null,true)];
        }
        $a=Account::where('server_id',$server)->lockForUpdate()->first();$t=$tld?Tld::whereKey($tld)->lockForUpdate()->first():null;
        $rules=new PricingRules;
        try{$rule=$t?$rules->rule($t,true):$rules->defaultRule(true);}catch(\Throwable){$rule='unavailable';}
        $live=null;
        if($a?->environment==='live'){
            try{$b=AccountBindings::binding($a);$live=['current'=>EnomLiveActivation::current($b),'registration'=>EnomLiveActivation::registrationAccepted($b),'renewal'=>EnomTestRenewal::accepted($b),'management'=>RegistrarRegistry::settings($b)->managementAccepted(),'transfer'=>EnomTestTransfer::accepted($b)];}
            catch(\Throwable){$live='unavailable';}
        }
        return ['server_id'=>$server,'binding'=>$a?->account_fingerprint,'processing'=>$a?->processing_enabled,'tld_id'=>$tld,
            'rule'=>$rule,'offer'=>$t?['revision'=>$t->catalogue_revision,'intent'=>$t->catalogue_intent]:null,
            'history'=>array_map(function($action)use($a){try{$b=$a?AccountBindings::binding($a):null;$v=$b?HistoryAcceptances::load($b,$action):null;
                // Built-in TEST values are not a saved setting, so the review names them as built in.
                return $v?['timezone'=>$v->timezone,'lag'=>$v->lagSeconds,'retention'=>$v->retentionSeconds,'vocabulary'=>$v->vocabulary,...(HistoryAcceptances::builtIn($b,$action)?['source'=>'built_in']:[])]:null;}catch(\Throwable){return 'unavailable';}},[\Paymenter\Extensions\Servers\Domains\Data\Action::Register,\Paymenter\Extensions\Servers\Domains\Data\Action::Renew,\Paymenter\Extensions\Servers\Domains\Data\Action::Transfer]),
            'sellers'=>SalesPolicy::when($t,fn($q)=>$q->where('tld',$t->tld))->limit($t?1:0)->lockForUpdate()->get()->map(fn($p)=>['tld'=>$p->tld,'server'=>$p->server_id,'revision'=>$p->revision,'register'=>$p->register_enabled,'transfer'=>$p->transfer_enabled])->all(),
            'prices'=>Price::where('server_id',$server)->when($t,fn($q)=>$q->where('tld',$t->tld))->orderBy('id')->limit($t?12:0)->lockForUpdate()->get()->map(fn($p)=>['id'=>$p->id,'revision'=>$p->revision,'hold'=>$p->hold_reason])->all(),
            ...(in_array($this->action,['activate','renewal_billing','test_renewal','live_renewal'],true)?['renewal_billing'=>RenewalBillingSettings::read($server,true)]:[]),
            ...($this->action==='price_freshness'?['price_freshness'=>\Paymenter\Extensions\Servers\Domains\Catalogue\CatalogueFreshness::readableForAccount($server)?->hours??'unavailable']:[]),
            ...($this->action==='call_limits'?['call_limits'=>$a?ApiCallLimits::forAccount($a):null]:[]),
            ...($this->action==='restore_cost'?['restore_cost'=>RestoreCost::read($server)]:[]),
            ...($this->action==='unpaid_hold'?['unpaid_hold'=>UnpaidHoldSetting::minutes($server)]:[]),
            'live_activation'=>$live,
            ...($this->action==='late_renewal'?['late_renewal'=>$a?EnomLateRenewal::stored(AccountBindings::binding($a)):false]:[]),
            'snapshot'=>self::stamp($server,$tld,true)];
    }
    /** Outcome audit grants no authority; retain it even if permissions or the saved state changed during I/O. */
    public function finish(string $phase,?array $outcome=null): void
    {DB::transaction(function()use($phase,$outcome){$this->lockAccounts();$this->record($phase,$outcome);});}
    public function local(\Closure $write,string $phase='completed'): mixed
    {
        // Activate composes the existing feature writers in this same reviewed transaction and audit.
        if($this->activating&&DB::transactionLevel()===1){return $write();}
        if(DB::transactionLevel()!==0){throw new \LogicException('Staff review owns its transaction.');}
        return DB::transaction(function()use($write,$phase){$this->lockActor();
            // Template edits lock the profile before its account settings; keep the same order before stamp().
            $this->lockAccounts();$this->check();
            $this->activating=$this->action==='activate';
            try{$v=$write();$this->record($phase);return $v;}finally{$this->activating=false;}
        });
    }
}
