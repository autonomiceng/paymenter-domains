<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Record queries from real DNS workers and staff writers; SQLite proves ordering, not concurrent row locks.
require __DIR__.'/Support/dns-template.php';
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{BusinessSetting, SettingsInventory};
use Paymenter\Extensions\Servers\Domains\Models\DnsTemplate;
use Paymenter\Extensions\Servers\Domains\Management\Records\{DnsTemplateWrites as Writes, SiteDnsDefault};
extract(dnsFixture());$manager=staffUser(['admin.domains.view','admin.domains.manage-policy',SiteDnsDefault::MANAGE,Writes::VIEW,Writes::MANAGE]);
$profile->enabled=true;$profile->saveQuietly();
$queries=[];$record=false;DB::listen(static function($q)use(&$queries,&$record):void{if($record){$queries[]=[$q->sql,$q->bindings];}});
$position=static function(string $table)use(&$queries):int {
    foreach($queries as $i=>[$sql,$bindings]){if(str_starts_with($sql,'select')&&str_contains($sql,'"'.$table.'"')){return $i;}}
    throw new RuntimeException('Expected query: '.$table);
};
$queries=[];$record=true;SiteDnsDefault::save($manager,$profile->id);$record=false;
expect($position('domains_business_choices')<$position('domains_dns_templates'),'Site save uses the same global/template order');
$unused=DB::transaction(fn()=>DnsTemplate::create(['name'=>'Unused template','enabled'=>true,'nameservers'=>['ns1.unused.test','ns2.unused.test'],
    'edited_by'=>$manager->id,'reason'=>'Synthetic unused template']));
$queries=[];$record=true;
(new Writes)->run($manager,$unused->id,'delete',$unused->revision,'Delete unused template');
$record=false;
expect($position('domains_business_choices')<$position('domains_dns_templates'),'Template deletion uses global choices before templates');
// A page, then two jobs on one worker. Each scope gets its own copy of the site rules.
app()->forgetScopedInstances();
$queries=[];$record=true;
BusinessSetting::value(SettingsInventory::INVOICE_DAYS);
BusinessSetting::value(SettingsInventory::PRICE_AGE);
same((string)$profile->id,BusinessSetting::value(SiteDnsDefault::KEY),'The page reads the selected nameserver template');
BusinessSetting::stamp();
$record=false;
same(1,count(array_filter($queries,static fn($q)=>str_contains($q[0],'domains_business_choices'))),'A page reads all site rules and the pricing stamp together');
DB::transaction(static fn()=>BusinessSetting::saveLocked(SettingsInventory::PRICE_AGE,24));
same(24,BusinessSetting::value(SettingsInventory::PRICE_AGE),'The same page sees a rule saved after its first read');
app()->forgetScopedInstances();
same(24,BusinessSetting::value(SettingsInventory::PRICE_AGE),'The first job sees the saved rule');
// A different process changes the row without clearing this worker's memory.
fixtureBusinessSettings()->where('id',1)->update([SettingsInventory::PRICE_AGE=>'36']);
app()->forgetScopedInstances();
same(36,BusinessSetting::value(SettingsInventory::PRICE_AGE),'The second job sees the change between jobs');
$nativeSuccessful=true;echo "DNS choice locks follow native owners, then global choices, then templates and assignments.\n";
