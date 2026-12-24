<?php
// Enom 444f31c DomainController record inputs; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Records;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\RegistrarProfile;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{ManagementPayload, OwnerFormValidation};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles;
/** Browser adaptation only. The existing driver and engine revalidate and authorize the request. */
final class OwnerRecordInput
{
    public static function payload(string $action, #[\SensitiveParameter] array $p, string $name, string $registrar): array
    {
        $errors=[];
        $check=static function(string $field, \Closure $validate)use(&$errors):void {
            try { $validate(); } catch (\Throwable) { $errors[]=$field; }
        };
        if (str_starts_with($action,'ds_')) {
            $ds=is_array($p['ds']??null)?$p['ds']:[];$taken=$action==='ds_add'?(Profiles::of($registrar)?->dsTypes??RegistrarProfile::COMMON_DS):[];
            foreach (['key_tag','algorithm','digest_type'] as $f) {
                $check('ds.'.$f,static function()use($ds,$f,$taken):void {
                    $v=ManagementPayload::integer($ds[$f]??null);
                    if (isset($taken[$f])&&!in_array($v,$taken[$f],true)) { throw new \DomainException; }
                });
            }
            $digestTuple=[...$ds,'algorithm'=>13,'key_tag'=>0];
            $check('ds.digest',static fn()=>ManagementPayload::ds($digestTuple)); $result=['ds'=>$ds];
            // The confirm step says what removing it does, the last one too.
            if ($action==='ds_delete') { $result['confirm_last_delete']=($p['confirmed']??null)==='1'; }
        } else {
            $host=$p['host']??'';
            $check('glue.host',static fn()=>ManagementPayload::normalize('glue_delete',['host'=>$host],$name,$registrar));
            $result=['host'=>$host];
            if ($action!=='glue_delete') {
                $ip=$p['ip']??'';
                // One address per host at every registrar: NameSilo can't list a host with several.
                $check('glue.ip',static fn()=>str_contains($ip,',')?throw new \DomainException:ManagementPayload::normalize('glue_add',['host'=>$host,'ip'=>$ip],$name,$registrar));$result['ip']=$ip;
            }
        }
        if ($errors) { throw new OwnerFormValidation(array_values(array_unique($errors))); }
        return $result;
    }
}
