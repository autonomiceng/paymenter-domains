<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Reminders;

use App\Models\{Server,User};
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffHoldingReview;

final readonly class NoticeReviews
{
    public function __construct(private Clock $clock) {}
    public function offer(?User $actor,Domain $d): ?string
    {
        try{
            // Most domains have nothing to review, and then nothing else is read.
            if(!$actor||!self::alerts($d)->exists()&&!Audit::openNotices((int)$d->id,(int)$d->user_id)->exists()){return null;}
            return StaffHoldingReview::ticket((int)$actor->id,(int)$d->id,'notice_review',self::stamp($this->facts($d,(int)$actor->id,false)),$this->clock);
        }catch(\Exception){return null;}
    }
    private static function alerts(Domain $d): Builder
    { return DB::table('domains_obligation_alerts')->where('domain_id',$d->id)->where('generation',$d->authority_generation)->whereIn('code',['template_failed','reminder_failed'])->whereNull('resolved_at'); }
    private function facts(Domain $seed,int $actor,bool $lock): array
    {
        $users=User::whereKey([$seed->user_id,$actor])->orderBy('id')->when($lock,fn($q)=>$q->lockForUpdate())->get()->keyBy('id');
        $staff=$users->get($actor);$staff?->setRelation('role',$staff->role()->when($lock,fn($q)=>$q->lockForUpdate())->first());
        if(!$users->has($seed->user_id)||!$staff?->hasPermission('admin.domains.view')||!$staff->hasPermission('admin.domains.manage-policy')){throw new \DomainException('Current notice review permission required.');}
        $s=Server::whereKey($seed->server_id)->when($lock,fn($q)=>$q->lockForUpdate())->firstOrFail();
        $a=Account::where('server_id',$s->id)->when($lock,fn($q)=>$q->lockForUpdate())->firstOrFail();
        $d=Domain::whereKey($seed->id)->when($lock,fn($q)=>$q->lockForUpdate())->firstOrFail();
        if(!$s->enabled||$s->extension!=='Domains'||$d->server_id!==$seed->server_id||$d->user_id!==$seed->user_id||$d->account_fingerprint!==$a->account_fingerprint){throw new \DomainException('Holding identity changed.');}
        $alerts=$staff->hasPermission(StaffSettingsReview::permission('alert_review'))?self::alerts($d)->orderBy('id')->when($lock,fn($q)=>$q->lockForUpdate())->get()->all():[];
        $notices=$staff->hasPermission(StaffSettingsReview::permission('delivery_review'))?Audit::openNotices((int)$d->id,(int)$d->user_id)->orderBy('id')->when($lock,fn($q)=>$q->lockForUpdate())->get()->all():[];
        foreach($notices as $n){Audit::details($n);}
        if(!$alerts&&!$notices){throw new \DomainException('No current notices to review.');}
        return [[(int)$d->id,(int)$d->user_id,(int)$s->id,$d->account_fingerprint,$d->authority_generation],$alerts,$notices];
    }
    private static function stamp(array $facts): string
    {return hash('sha256',json_encode($facts,JSON_THROW_ON_ERROR));}
    public function review(User $actor,int $domain,string $ticket,bool $confirmed): void
    {
        OperationClaims::outside();$seed=Domain::findOrFail($domain);
        DB::transaction(function()use($actor,$seed,$ticket,$confirmed):void {
            $facts=$this->facts($seed,(int)$actor->id,true);[$identity,$alerts,$notices]=$facts;[$id,$owner,$server]=$identity;
            $now=$this->clock->now()->getTimestamp();
            $t=StaffHoldingReview::open($ticket,['actor'=>(int)$actor->id,'domain'=>$id,'action'=>'notice_review','stamp'=>self::stamp($facts)],$now);
            if(!$confirmed||!$t){throw new \DomainException('Notice evidence changed. Reload this page.');}
            foreach(['alert_review'=>$alerts,'delivery_review'=>$notices] as $action=>$rows){foreach($rows as $r){
                // A ticket reviews each row once, even when a retry restores identical evidence.
                $key=hash('sha256',"notice_review\0{$t['key']}\0{$action}\0{$r->id}");if(Audit::used($key,true)){throw new \DomainException('Notice evidence changed. Reload this page.');}
                if($action==='delivery_review'){if(!Audit::closeNotice((int)$r->id,'notice_reviewed',$now)){throw new \DomainException('Notice outcome changed.');}}
                else{ObligationAlerts::resolveReviewed((int)$r->id,$now);}
                Audit::append($server,'staff_settings',['actor_id'=>(int)$actor->id,'action'=>StaffSettingsReview::ACTIONS[$action],'reason'=>'Checked from the domain page.','phase'=>'completed','at'=>gmdate(DATE_ATOM,$now),'input'=>[$action==='delivery_review'?'delivery_id':'alert_id'=>(int)$r->id]],$key,'server',$owner);
            }}
            if($notices&&!Audit::openNotices($id,$owner)->exists()){ObligationAlerts::resolveDomain($id,['delivery_uncertain'],$now);}
        });
    }
}
