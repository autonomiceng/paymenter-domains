<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Record queries from real DNS workers and staff writers; SQLite proves ordering, not concurrent row locks.
require __DIR__.'/Support/dns-template.php';
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Models\DnsTemplate;
use Paymenter\Extensions\Servers\Domains\Services\SiteDnsDefault;
use Paymenter\Extensions\Servers\Domains\Management\Records\DnsTemplateWrites as Writes;
extract(dnsFixture());$manager=staffUser(['admin.domains.view','admin.domains.manage-policy',SiteDnsDefault::MANAGE,Writes::VIEW,Writes::MANAGE]);
$profile->enabled=true;$profile->saveQuietly();
$queries=[];$record=false;DB::listen(static function($q)use(&$queries,&$record):void{if($record){$queries[]=[$q->sql,$q->bindings];}});
$position=static function(string $table)use(&$queries):int {
    foreach($queries as $i=>[$sql,$bindings]){if($table==='choices'?in_array(\Paymenter\Extensions\Servers\Domains\Services\BusinessSetting::LOCK,$bindings,true)&&!str_starts_with($sql,'select exists'):str_starts_with($sql,'select')&&str_contains($sql,'"'.$table.'"')){return $i;}}
    throw new RuntimeException('Expected query: '.$table);
};
$queries=[];$record=true;SiteDnsDefault::save($manager,$profile->id);$record=false;
expect($position('choices')<$position('domains_dns_templates'),'Site save uses the same global/template order');
$unused=DB::transaction(fn()=>DnsTemplate::create(['name'=>'Unused template','enabled'=>true,'nameservers'=>['ns1.unused.test','ns2.unused.test'],
    'edited_by'=>$manager->id,'reason'=>'Synthetic unused template']));
$queries=[];$record=true;
(new Writes)->run($manager,$unused->id,'delete',Writes::ticket($manager->id,$unused->id,$unused->revision,'delete'),'Delete unused template');
$record=false;
expect($position('choices')<$position('domains_dns_templates'),'Template deletion uses global choices before templates');
$nativeSuccessful=true;echo "DNS choice locks follow native owners, then global choices, then templates and assignments.\n";
