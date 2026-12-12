<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Records;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory;
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\Services\{BusinessSetting, SiteDnsDefault};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReason;
use App\Models\User;
use Paymenter\Extensions\Servers\Domains\Dns\RoutingProfile;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Staff;
use Paymenter\Extensions\Servers\Domains\Models\{DnsTemplate};
/** Revision-checked DNS template edits and replay protection. */
final class DnsTemplateWrites
{
    public const VIEW='admin.domains.dns.view',MANAGE='admin.domains.dns.manage';
    public const UNREADABLE='Saved DNS records cannot be read. Ask your site admin to restore this template.';
    public const INVENTORY=SettingsInventory::DNS_TEMPLATE_REVISION;
    public const CHANGED='The saved details changed. Reload and try again.';
    public const RELOAD='Reload and try again.';
    public const TARGETS_INVALID='Enter one DNS target per line.';
    public static function inventoryRevision(bool $lock=false): int
    {
        $row=BusinessSetting::row(self::INVENTORY,$lock);
        if(!$row){return SettingsInventory::BUSINESS[self::INVENTORY]['default'];}
        $revision=filter_var($row->value,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>PHP_INT_MAX-1]]);
        return $revision!==false && $row->value===(string)$revision?$revision:-1;
    }
    public static function advanceInventory(?int $expected=null): void
    {
        $revision=self::inventoryRevision(true);
        if($revision<0 || ($expected!==null && $revision!==$expected)){throw new \DomainException(self::CHANGED);}
        BusinessSetting::saveLocked(self::INVENTORY,(string)($revision+1));
    }
    public static function authorize(User $actor): void
    { abort_unless(Staff::allows($actor,self::VIEW) && Staff::allows($actor,self::MANAGE),403); }
    public function run(User $actor,int $id,string $action,int $revision,string $reason,array $input=[],?int $defaultId=null): void
    {
        self::authorize($actor);$reason=trim($reason);
        StaffReason::require($reason);
        DB::transaction(function()use($actor,$id,$action,$revision,$reason,$input,$defaultId):void {
            self::authorize($actor);
            self::advanceInventory($id?null:$revision);
            $row=$id?DnsTemplate::whereKey($id)->lockForUpdate()->firstOrFail():new DnsTemplate;
            if($id && (int)$row->revision!==$revision){throw new \DomainException(self::CHANGED);}
            if($action==='save'){
                if($defaultId!==null && (SiteDnsDefault::uses($id,true) ? $id : 0) !== $defaultId){throw new \DomainException('The default nameservers changed. Reload the page and try again.');}
                if(SiteDnsDefault::uses($id,true)){SiteDnsDefault::authorize($actor);}
            }
            if($row->exists&&$row->readProfile()===null&&$action!=='delete'){throw new \DomainException(self::UNREADABLE);}
            $before=$row->exists?$row->revision:0;
            if($action==='enable'){
                if(!$row->exists || $row->enabled){throw new \DomainException('Reload the disabled profile first.');}$row->enabled=true;$row->edited_by=$actor->id;$row->reason=$reason;
            }elseif(in_array($action,['disable','delete'],true)){
                if(!$row->exists){throw new \DomainException(self::RELOAD);}
                if($reasonBlocked=SiteDnsDefault::usesRefusal((int)$row->id,true)){throw new \DomainException($reasonBlocked);}
                if($action==='delete'){
                    // Delete only an unreferenced template here; the audit remains append-only.
                    Audit::append($row->id,'dns_profile_deleted',['actor_id'=>$actor->id,
                        'reason'=>$reason,'before_revision'=>(string)$before,
                        'after_revision'=>(string)($before+1),'data'=>['name'=>$row->name],'at'=>now()],null,'dns_profile');
                    $row->newQuery()->whereKey($row->id)->delete();self::authorize($actor);return;
                }
                if(!$row->enabled){throw new \DomainException(self::CHANGED);}
                $row->enabled=false;$row->edited_by=$actor->id;$row->reason=$reason;
            }elseif($action==='save'){
                $row->edited_by=$actor->id;$row->reason=$reason;
                $row->name=(string)($input['name']??'');self::requireUniqueName($row->name,$row->exists?(int)$row->id:null,true);
                $records = self::routingProfile($input);
                $row->nameservers = $records->nameservers;
            }else{throw new \DomainException(self::RELOAD);}
            $row->revision=$before+1;
            $row->save();
            self::authorize($actor);
        });
    }
    /** Templates are told apart by name in every list and choice, so two may not share one that looks the same: ignoring
     * case, spaces, invisible format characters (zero-width space, soft hyphen) and compatibility forms (fullwidth letters). */
    public static function requireUniqueName(string $name,?int $except=null,bool $lock=false): void
    {
        $key=self::nameKey($name);
        foreach(DnsTemplate::when($except,fn($q)=>$q->whereKeyNot($except))->when($lock,fn($q)=>$q->lockForUpdate())->pluck('name') as $other){
            if(self::nameKey((string)$other)===$key){throw new \DomainException('A DNS template named "'.trim($name).'" already exists. Choose another name.');}
        }
    }
    private static function nameKey(string $name): string
    {
        $folded=class_exists(\Normalizer::class)?(\Normalizer::normalize($name,\Normalizer::FORM_KC)?:$name):$name;
        $visible=preg_replace('/\p{Cf}+/u','',$folded)??$folded;
        return mb_strtolower(trim(preg_replace('/\s+/u',' ',$visible)??$visible));
    }
    public static function routingProfile(array $input): RoutingProfile
    {
        return new RoutingProfile(self::lines($input['nameservers'] ?? ''));
    }
    private static function lines(mixed $value): array
    { if(!is_string($value) || strlen($value)>8192){throw new \DomainException(self::TARGETS_INVALID);}return array_values(array_filter(array_map('trim',preg_split('/\R/',$value)))); }
}
