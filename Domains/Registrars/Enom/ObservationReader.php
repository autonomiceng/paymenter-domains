<?php
// Enom 444f31c named snapshot reads; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom;
use Paymenter\Extensions\Servers\Domains\Contracts\ObservationReader as ReadPort;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, RequestContext};
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementRequest;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{LoginRefused, ReadDeferred, ReadFailure};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\{Environment as WireEnvironment,ReadCommand as R,ResponseParser,ProtocolResult};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomSendRefused;
/** Read-only composition over the accepted identity/record discovery contract. */
final class ObservationReader implements ReadPort
{
    private readonly Management $management;
    private readonly \SensitiveParameterValue $exchange;
    public function __construct(private readonly AccountBinding $binding, #[\SensitiveParameter] \Closure $exchange)
    {
        if ($binding->registrarKey!=='enom') { throw new \InvalidArgumentException('Wrong observation registrar.'); }
        $this->management=new Management($binding,$exchange);$this->exchange=new \SensitiveParameterValue($exchange);
    }
    public function bindsTo(AccountBinding $binding): bool { return $this->binding->matches($binding); }
    public function observationCapabilities(): array { return $this->management->observationCapabilities(); }
    public function discover(ManagementRequest $r,RequestContext $c,array $knownGlue=[]): array
    {
        // Keep the combined refresh's existing 11-host rotation. Reserve the contact and verification reads.
        $hasSnapshot=$c->observationReply($r->name,R::Info->value)!==null;
        $out=$this->management->discover($r,$c,$knownGlue,reservedReads:$hasSnapshot?2:6,maxGlueReads:$hasSnapshot?11:13);
        $out['settings']=array_fill_keys(['nameservers','contacts','flags'],['state'=>'unknown','facts'=>[]]);
        if ($out['read_ended']??false) { return $out; }
        $reads=['nameservers'=>function()use(&$out,$r,$c):void {
            $out['settings']['nameservers']=['state'=>'complete','facts'=>['nameservers'=>ManagementRead::nameservers($this->get($r,$c,R::Nameservers))]];
        },'contacts'=>function()use(&$out,$r,$c):void {
            $contacts=Contacts::read($this->get($r,$c,R::Contacts));
            if ($contacts===null) { throw new \DomainException('Contacts unavailable.'); }
            // Enom can return empty owner fields on an imported domain. An omitted field or role still leaves a gap.
            $complete=true;
            foreach (['registrant','admin','tech','auxbilling'] as $role) {
                if (($contacts['collected'][$role]??null)===false) { if ($role==='registrant') { $complete=false; } continue; }
                foreach (['first_name','last_name','address1','city','postal_code','country','email_address','phone'] as $field) {
                    if (!is_string($contacts['contacts'][$role][$field]??null)) { $complete=false; }
                }
            }
            $out['settings']['contacts']=['state'=>$complete?'complete':'partial','facts'=>$contacts];
            if (!$complete) { throw new \DomainException('Contacts partial.'); }
        },'flags'=>function()use(&$out,$r,$c):void {
            $locked=Driver::flag($this->get($r,$c,R::Lock)->value('reg-lock'));
            $auto=Driver::autoRenew($this->get($r,$c,R::Renewal));
            $privacy=ManagementRead::privacy($this->get($r,$c,R::Privacy));
            $facts=['locked'=>$locked,'auto_renew'=>$auto,'privacy'=>$privacy['enabled']];
            $out['settings']['flags']=['state'=>in_array(null,$facts,true)?'partial':'complete','facts'=>$facts];
        }];
        foreach ($reads as $family=>$read) { try { $read(); } catch (\Throwable $e) { if (!ReadFailure::family($out,$family,$e)) { break; } } }
        // Optional: a missing RAA reply must not put an otherwise readable domain on hold.
        if (empty($out['read_ended']) && $c->budget->remaining()) {
            try { $out['verification']=self::verification($this->get($r,$c,R::Verification),$r->name); }
            catch (LoginRefused|\PDOException $e) { throw $e; }
            catch (\DomainException|\RuntimeException) { $out['verification']=null; }
        }
        return $out;
    }
    /** email: where the registrar says the link went. The registrant address is no stand-in: an unnamed address stays null. */
    private static function verification(ProtocolResult $reply, string $name): ?array
    {
        $domain=$reply->value('domain','');
        if (!is_string($domain) || ($domain!=='' && strcasecmp($domain,$name)!==0)) { return null; }
        $status=$reply->value('verificationstatus');
        $suspended=Driver::flag($reply->value('issuspended'))===true || $status==='Suspended';
        $required=match ($status) {
            'Verified'=>false, 'Unverified','Pending Suspension','Suspended'=>true, default=>null,
        };
        if ($required===null || $suspended && !$required) { return null; }
        $raw=$reply->value('tobesuspendeddate');
        $due=null;
        if ($required && !$suspended && is_string($raw) && preg_match('~^(\d{1,2})/(\d{1,2})/(\d{4})(?: \d{1,2}:\d{2}:\d{2} [AP]M)?$~D',$raw,$m)
            && checkdate((int)$m[1],(int)$m[2],(int)$m[3])) { $due=sprintf('%04d-%02d-%02d',$m[3],$m[1],$m[2]); }
        // Unverified is also the normal state of names with no outstanding request.
        if ($status==='Unverified' && !$suspended && ($raw===null || $raw==='')) { $required=false; }
        return ['required'=>$required,'suspension'=>$suspended?'email':null,'due'=>$due,'email'=>$reply->value('emailaddress')?:null,
            'deadline_unknown'=>$required && !$suspended && $due===null];
    }
    private function get(ManagementRequest $r,RequestContext $c,R $command): ProtocolResult
    {
        $parts=explode('.',$r->name,2);$p=$command===R::Verification?['DomainName'=>$r->name]:['SLD'=>$parts[0],'TLD'=>$parts[1]];$command->validate($p);
        $origin=WireEnvironment::from($this->binding->environment->value)->origin();
        OperationClaims::outside();$this->binding->requireMatch($r->binding);$this->binding->requireMatch($c->binding);
        $observed=$c->observationReply($r->name,$command->value);
        if ($observed!==null) { return $observed; }
        try { $body=$c->withinRead($this->binding,fn($remaining)=>($this->exchange->getValue())($origin,$command->value,$p,min(25000,$remaining))); }
        catch (ReadDeferred|EnomSendRefused|\PDOException $e) { throw $e; }
        catch (\Throwable) { throw new \RuntimeException(\Paymenter\Extensions\Servers\Domains\Contracts\ManagementProtocol::TRANSPORT_UNAVAILABLE); }
        if (!is_string($body)||strlen($body)>1048576) { throw new \DomainException(\Paymenter\Extensions\Servers\Domains\Contracts\ManagementProtocol::RESPONSE_UNAVAILABLE); }
        $v=(new ResponseParser)->parse($command,$body);
        $c->requireReadSuccess($v->failure());
        if ($v->status!=='success') { throw new \DomainException('Observation read failed.'); }return $v;
    }
    public function __debugInfo(): array { return []; }
    public function __serialize(): never { throw new \LogicException('Observation ports are server-only.'); }
}
