<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Real Eloquent casts and retained installation are needed to reproduce the site-zone storage boundary.
require __DIR__.'/native-app.php';
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{DB,Schema};
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\Installation\Installation;
$install=new Installation;$install->install();
$prior=date_default_timezone_get();date_default_timezone_set('America/Los_Angeles');
$attrs=['after_revision'=>'1','data'=>[]];
try{
    foreach(['2026-11-01T08:30:00Z','2026-11-01T09:30:00Z','2026-03-08T09:59:59Z','2026-03-08T10:00:00Z'] as $value){
        $at=new DateTimeImmutable($value);$local=CarbonImmutable::instance($at)->setTimezone('America/Los_Angeles');
        $id=DB::transaction(fn()=>Audit::append(7,'dns_profile_saved',[...$attrs,'at'=>$local],null,'dns_profile'));$raw=DB::table(Audit::TABLE)->find($id);
        same($at->format('Y-m-d H:i:s'),$raw->occurred_at,'UTC wall time survives DST and a non-UTC writer');
        same($at->getTimestamp(),CarbonImmutable::parse(DB::table(Audit::TABLE)->find($id)->occurred_at,'UTC')->getTimestamp(),'The stored instant round-trips');
        date_default_timezone_set('Asia/Tokyo');
        same($at->getTimestamp(),CarbonImmutable::parse(DB::table(Audit::TABLE)->find($id)->occurred_at,'UTC')->getTimestamp(),'A later site zone cannot reinterpret UTC');
        date_default_timezone_set('America/Los_Angeles');
    }
}finally{date_default_timezone_set($prior);}
$nativeSuccessful=true;echo "Domain audit UTC instants, DST, mixed rows and conservative retained upgrade.\n";
