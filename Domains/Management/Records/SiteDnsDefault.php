<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Records;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{BusinessSetting, SettingsInventory};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\AcquisitionSetup;
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts;
use App\Models\User;
use Illuminate\Support\Facades\{Cache,DB};
use Paymenter\Extensions\Servers\Domains\Dns\RoutingProfile;
use Paymenter\Extensions\Servers\Domains\Models\{Account,DnsTemplate};
/** The DNS template selected for new registrations. */
final class SiteDnsDefault
{
    public const KEY=SettingsInventory::SITE_DNS_TEMPLATE;
    public const MANAGE='admin.domains.settings.new_domain_dns';
    public const NONE='New domains have no nameservers to use. Choose a template in Domains > DNS templates.';
    public const MISSING='Choose a default DNS template for new domains.';
    public const REPLACE='Choose another template for new domains first.';
    public const RETAINED='This template is saved for new domains but cannot be used. Choose another template for new domains first.';
    public const ASK='Ask staff who can change the default nameservers.';
    private static function row(bool $lock=false): ?object
    { return BusinessSetting::row(self::KEY,$lock); }
    private static function reference(?object $row): ?int
    {
        $value=$row?->value;
        if(!is_string($value)||!ctype_digit($value)){return null;}
        $id=(int)$value;
        return $id>0 && (string)$id===ltrim($value,'0')?$id:null;
    }
    private static function usable(?object $row,bool $lock=false): ?DnsTemplate
    {
        $id=self::reference($row);
        $p=$id!==null?DnsTemplate::whereKey($id)->when($lock,fn($q)=>$q->lockForUpdate())->first():null;
        return ($p?->enabled && $p->readProfile() !== null)?$p:null;
    }
    private static function saves(?object $row,int $id): bool
    { return self::reference($row)===$id; }
    public static function profile(bool $lock=false): ?DnsTemplate
    { return self::usable(self::row($lock),$lock); }
    public static function uses(int $id,bool $lock=false): bool
    { return self::saves(self::row($lock),$id); }
    /** Why a saved reference keeps this template, or null. Unusable references stay protected. */
    public static function usesRefusal(int $id,bool $lock=false): ?string
    {
        $row=self::row($lock);
        if(!self::saves($row,$id)){return null;}
        return self::usable($row,$lock)?->id===$id?self::REPLACE:self::RETAINED;
    }
    /** DNS template list markers from one settings read. @return array<int,string> */
    public static function marks(): array
    {
        $row=self::row();
        $id=self::reference($row);
        if($id===null){return [];}
        return [$id=>self::usable($row)?->id===$id?'Used for new domains':'Saved for new domains but cannot be used'];
    }
    /** Called only after lifecycle initialization has proved and installed the retained schema. */
    public static function ensure(): void
    {
        Cache::lock('domains-site-dns-default',30)->block(5,static function():bool {
            return DB::transaction(static function():bool {
                BusinessSetting::lock();
                if(self::row(true)!==null){return false;} // Deployment changes never move a saved choice.
                $names=config('domains.site_dns_default.nameservers');
                if(!is_array($names) || !$names){return false;}
                try{$routing=new RoutingProfile($names);}catch(\InvalidArgumentException|\TypeError){return false;}
                try{self::validateRegistrars($routing->nameservers);}catch(\DomainException){return false;}
                // System installation has no staff actor. Quiet maintenance preserves normal staff validation.
                $p=new DnsTemplate(['name'=>'Site DNS','nameservers'=>$routing->nameservers,'enabled'=>true,'edited_by'=>0,'reason'=>'Deployment DNS default']);
                DnsTemplateWrites::advanceInventory();
                $p->saveQuietly();
                self::write($p);
                Audit::append($p->id,'deployment_dns_default',['reason'=>'Deployment DNS default','after_revision'=>'1','data'=>['profile_id'=>$p->id],'at'=>now()],null,'dns_profile');
                return true;
            });
        });
    }
    public static function authorize(User $actor): void
    {
        $staff=\Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::class;
        abort_unless($staff::allows($actor,$staff::POLICY) && $staff::allows($actor,self::MANAGE),403);
    }
    public static function save(User $actor,int $id): void
    {
        self::authorize($actor);
        Cache::lock('domains-site-dns-default',30)->block(5,static function()use($actor,$id):void {
            DB::transaction(static function()use($actor,$id):void {
                self::authorize($actor);BusinessSetting::lock();
                $p=DnsTemplate::whereKey($id)->lockForUpdate()->first();
                if(!($p?->enabled && $p->readProfile() !== null)){throw new \DomainException('Choose an enabled DNS template.');}
                self::validateRegistrars($p->nameservers);
                $before=self::reference(self::row(true));self::write($p);
                Audit::append(0,'site_dns_default_changed',['actor_id'=>$actor->id,
                    'reason'=>'Site DNS default changed','before_revision'=>(string)$before,'after_revision'=>(string)$id,
                    'data'=>['profile_id'=>$id],'at'=>now()],null,'site_dns');
            });
        });
    }
    /** Paused processing still represents a connected registrar and must support the saved default. */
    public static function validateRegistrars(array $nameservers): void
    {
        if($rule=self::rule($nameservers)){throw new \DomainException($rule.' Update this DNS template or choose another one.');}
    }
    /** Whether new registrations through this registrar can send the selected template's nameservers. Read once per batch. */
    public static function serves(string $registrar): bool
    {
        $p=self::profile();
        try{return $p!==null && AcquisitionSetup::nameservers($registrar,$p->nameservers)!==[];}catch(\InvalidArgumentException){return false;}
    }
    /** The staff fix when new registrations have no nameservers they can send. */
    public static function fix(bool $canEdit): string
    { return $canEdit?self::NONE:'New domains have no nameservers to use. '.self::ASK; }
    /** Whether every connected registrar accepts these nameservers, so a save would not refuse them. */
    public static function fits(array $nameservers): bool{return self::rule($nameservers)===null;}
    private static function rule(array $nameservers): ?string
    {
        foreach(Account::orderBy('registrar_key')->distinct()->pluck('registrar_key') as $registrar){
            try{AcquisitionSetup::nameservers($registrar,$nameservers);}
            catch(\InvalidArgumentException){
                $max=Accounts::nameserverLimit($registrar);$label=Accounts::displayName($registrar)??'NameSilo';
                return count($nameservers)<2||count($nameservers)>$max?$label.' takes 2 to '.$max.' nameservers.':$label.' needs valid nameserver hostnames.';
            }
        }
        return null;
    }
    /** Deployment hosts, or why they cannot be used. Too many valid hosts is not a hostname problem. */
    private static function deployment(array $names): array|string
    {
        try{return (new RoutingProfile($names))->nameservers;}catch(\InvalidArgumentException|\TypeError){}
        try{$hosts=array_unique(array_map(static fn($host)=>\Paymenter\Extensions\Servers\Domains\Dns\DnsQuery::hostname($host),array_values($names)));}
        catch(\InvalidArgumentException|\TypeError){return 'Deployment nameserver hostnames are invalid.';}
        return count($hosts)>13?'Deployment DNS default lists more than 13 nameservers.':'Deployment nameserver hostnames are invalid.';
    }
    /** Re-evaluate connected accounts on every read, including accounts added after installation.
     * Keep the saved reference intact; only staff can replace the default.
     */
    public static function refusal(bool $canEdit=true): ?string
    {
        $row=self::row();
        $p=self::usable($row);
        if($p){$cause=self::rule($p->nameservers);$fix='Update this DNS template or choose another one.';}
        else{
            $names=config('domains.site_dns_default.nameservers');
            if(!is_array($names) || !$names){return null;}
            $names=self::deployment($names);
            $cause=is_string($names)?$names:self::rule($names);$fix='Create and turn on a compatible DNS template, then choose it for the default nameservers.';
        }
        // Staff without the settings permission keep the cause and are sent to someone who can fix it.
        return $cause===null?null:$cause.' '.($canEdit?$fix:self::ASK);
    }
    private static function write(DnsTemplate $p): void
    {
        BusinessSetting::saveLocked(self::KEY,(string)$p->id);
    }
}
