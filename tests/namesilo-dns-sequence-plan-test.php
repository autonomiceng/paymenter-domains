<?php
// Synthetic offline sequence fixtures. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\{Dns,DnsSequence};
expect(is_file(dirname(__DIR__).'/Domains/Registrars/NameSilo/DnsSequence.php'),'DNS sequence freezes complete inventory and computes per-record deltas');
$reject=static function(callable $f):void {try{$f();}catch(DomainException){return;}throw new RuntimeException('Expected unsafe DNS sequence refusal');};
$a=['name'=>'@','type'=>'A','address'=>'192.0.2.1','mx_pref'=>10,'record_id'=>'oldA','ttl'=>300];
$txt=['name'=>'verify','type'=>'TXT','address'=>'  "synthetic"  ','mx_pref'=>10,'record_id'=>'oldT','ttl'=>7207];
$caa=['name'=>'@','type'=>'CAA','address'=>'0:future:ca.example.com','mx_pref'=>10,'record_id'=>'keepC','ttl'=>600];
$srv=['name'=>'_sip._tcp','type'=>'SRV','address'=>'1:443:target.example.com','mx_pref'=>10,'record_id'=>'keepS','ttl'=>900,'priority'=>0,'weight'=>1,'port'=>443,'target'=>'target.example.com.'];
$before=['state'=>'complete','records'=>[$a,$txt,$caa,$srv]];
// Two same-type rows have different TTLs; their saved source indexes only identify them in the original order.
$otherA=array_replace($a,['name'=>'www','record_id'=>'otherA','ttl'=>600]);
$original=['state'=>'complete','records'=>[$a,$otherA]];
$editor=DnsSequence::editor($original);
expect(!array_filter($editor['records'],fn($row)=>isset($row['record_id'])||isset($row['ttl'])),'The form never sees an ID or a TTL');
$new=['address'=>'192.0.2.2']+$editor['records'][0];
same([['oldA',300],['otherA',600]],array_map(fn($row)=>[$row['record_id'],$row['ttl']],DnsSequence::replacement($original,[[$new,0],[null,1]])['records']),'A changed and an untouched record keep their ID and TTL');
same([[null,DnsSequence::DEFAULT_TTL]],array_map(fn($row)=>[$row['record_id']??null,$row['ttl']],DnsSequence::replacement($original,[[['type'=>'TXT']+$new,0]])['records']),'Another type is a new record');
$updated=array_replace($a,['address'=>'192.0.2.2']);$added=array_diff_key(array_replace($txt,['name'=>'new','ttl'=>301]),['record_id'=>true]);
$steps=DnsSequence::plan('example.com',$before,[$updated,$added,$srv]);
same(['update','add','delete'],array_column($steps,'kind'),'One deterministic delta per writable change; opaque records are preserved');
same($a,$steps[0]['before'],'Update retains original ID and TTL');same($updated,$steps[0]['after'],'Update freezes exact requested content');
same($txt,$steps[2]['before'],'Deletion names the observed record');
$next=['state'=>'complete','records'=>[array_replace($updated,['record_id'=>'newA']),$txt,$caa,$srv]];
$proof=DnsSequence::confirm($before,$next,$steps[0],null);
same($next,$proof,'Unique independent readback recovers a lost update response and retains new ID');
same(null,DnsSequence::confirm($before,$next,$steps[0],'wrongID'),'Original acknowledged ID cannot be substituted');
same($next,DnsSequence::confirm($before,$next,$steps[0],'newA'),'Original acknowledgement still requires independent inventory');
same(null,DnsSequence::confirm($before,$before,$steps[0],null),'No observed mutation is not completion');
$ambiguous=$next;$ambiguous['records'][]=array_replace($updated,['record_id'=>'otherA']);
same(null,DnsSequence::confirm($before,$ambiguous,$steps[0],null),'Two matching new IDs remain ambiguous');
$unrelated=$next;$unrelated['records'][1]['ttl']=1;
same(null,DnsSequence::confirm($before,$unrelated,$steps[0],null),'An unrelated edit cannot be absorbed into the remaining preimage');
$one=['state'=>'complete','records'=>[$a]];$empty=['state'=>'complete','records'=>[]];
$del=DnsSequence::plan('example.com',$one,[])[0];
same($empty,DnsSequence::confirm($one,$empty,$del,null),'Explicit empty inventory proves final record deletion');
foreach(['unknown','partial'] as $state){$bad=['state'=>$state,'records'=>[$a]];$reject(fn()=>DnsSequence::plan('example.com',$bad,[]));same(null,DnsSequence::confirm($one,['state'=>$state,'records'=>[]],$del,null),'Unknown inventory never proves deletion');}
$reject(fn()=>DnsSequence::plan('example.com',$before,[array_replace($a,['type'=>'TXT'])]));
$reject(fn()=>DnsSequence::plan('example.com',$before,[array_replace($caa,['ttl'=>1])]));
$reject(fn()=>DnsSequence::plan('example.com',$before,[$a,$a]));
$reject(fn()=>DnsSequence::plan('example.com',$before,[array_replace($a,['record_id'=>'foreign'])]));
$reject(fn()=>DnsSequence::plan('example.com',$before,[array_diff_key($a,['ttl'=>true])]));
$reject(fn()=>DnsSequence::plan('example.com',$before,[$a,$txt,$srv])); // no writable changes
$dup=['state'=>'complete','records'=>[$a,array_replace($a,['record_id'=>'sameContent'])]];
$dupDel=DnsSequence::plan('example.com',$dup,[$a])[0];
same(['state'=>'complete','records'=>[$a]],DnsSequence::confirm($dup,['state'=>'complete','records'=>[$a]],$dupDel,null),'Duplicate content remains distinct by ID');
$add=DnsSequence::plan('example.com',$empty,[$added])[0];
$made=['state'=>'complete','records'=>[$added+['record_id'=>'made']]];
same($made,DnsSequence::confirm($empty,$made,$add,null),'Lost add response recovers only one new matching record');
same(null,DnsSequence::confirm($empty,['state'=>'complete','records'=>[$added+['record_id'=>'made'],$added+['record_id'=>'twice']]],$add,null),'Ambiguous add does not authorize another mutation');
// SRV is an ordinary type: changed, deleted and added one record at a time.
$moved=array_replace($srv,['address'=>'1:443:other.example.com','priority'=>20,'target'=>'other.example.com.']);
same([['kind'=>'update','before'=>$srv,'after'=>$moved]],DnsSequence::plan('example.com',$before,[$a,$txt,$moved]),'A changed SRV record is one update');
same([['kind'=>'delete','before'=>$srv]],DnsSequence::plan('example.com',$before,[$a,$txt]),'An SRV record left out is deleted');
$service=['service'=>'sip','protocol'=>'tcp','target'=>'other.example.com.','priority'=>20,'weight'=>1,'port'=>443];
same([['kind'=>'update','before'=>$srv,'after'=>$moved]],DnsSequence::plan('example.com',$before,DnsSequence::replacement($before,[[null,0],[null,1],[$service,2]])['records']),'A form save changes its own record only, a service too');
$off=array_replace($srv,['address'=>'0:0:.','weight'=>0,'port'=>0,'target'=>'.']);
same([['kind'=>'update','before'=>$off,'after'=>$moved]],DnsSequence::plan('example.com',['state'=>'complete','records'=>[$off]],[$moved]),'A switched-off service gets a real target');
// A new record goes in before the old one goes, except where the registrar can't hold both.
$order=static fn(array $saved,array $asked)=>array_column(DnsSequence::plan('example.com',['state'=>'complete','records'=>$saved],$asked),'kind');
$new=static fn(string $name,string $type,string $address)=>['name'=>$name,'type'=>$type,'address'=>$address,'mx_pref'=>10,'ttl'=>300];
same(['add','delete'],$order([$otherA],[$new('www','AAAA','2001:db8::1')]),'A changed type is added first');
same(['add','delete','add','delete'],$order([$a,$otherA],[$new('@','AAAA','2001:db8::1'),$new('www','CNAME','example.net.')]),'Only the record in the way of a CNAME goes first');
same(['delete','update'],$order([$otherA,$new('blog','CNAME','example.net.')+['record_id'=>'alias']],[array_replace($otherA,['name'=>'blog'])]),'A renamed record waits for the CNAME on its new name');
$full=array_map(static fn($i)=>array_replace($a,['name'=>'h'.$i,'record_id'=>'h'.$i]),range(1,50));
same(['delete','add'],$order($full,[...array_slice($full,1),$new('new','A','192.0.2.9')]),'A full list makes room first');
same(['delete','add','delete','add'],$order([$a,$otherA,...array_slice($full,2)],[...array_slice($full,2),$new('www','CNAME','example.net.'),$new('@','AAAA','2001:db8::1')]),'The record in the way makes the room when the list is full');
// A replaced identical request keeps only the exact row its earlier add confirmed.
$kept=array_replace($txt,['name'=>'new','ttl'=>301,'record_id'=>'made']);$ids=fn($rows)=>array_map(fn($r)=>$r['record_id']??null,$rows);$current=['state'=>'complete','records'=>[$a,$kept]];
$confirmed=[['input'=>['delta'=>$add],'before'=>['state'=>'complete','records'=>[$a]],'after'=>$current]];
same(['oldA','made'],$ids(DnsSequence::correlate('example.com',$current,[$a,$added],$confirmed)),'The confirmed add gives its row back its ID');
$reject(fn()=>DnsSequence::plan('example.com',$current,DnsSequence::correlate('example.com',$current,[$a,$added],$confirmed))); // nothing left to change
$changed=['state'=>'complete','records'=>[$a,array_replace($kept,['ttl'=>1])]];
same(['delete','add'],array_column(DnsSequence::plan('example.com',$changed,DnsSequence::correlate('example.com',$changed,[$a,$added],$confirmed)),'kind'),'A row changed since its add is not reused');
$other=array_replace($added,['address'=>'other']);
same(['oldA',null],$ids(DnsSequence::correlate('example.com',$current,[$a,$other],$confirmed)),'A different desired row takes no confirmed ID');
same(['oldA','made',null],$ids(DnsSequence::correlate('example.com',$current,[$a,$added,$added],$confirmed)),'One confirmed add names one row');
$twice=['state'=>'complete','records'=>[$a,$kept,$added+['record_id'=>'also']]];
same(['oldA',null],$ids(DnsSequence::correlate('example.com',$twice,[$a,$added],[['input'=>['delta'=>$add],'before'=>['state'=>'complete','records'=>[$a]],'after'=>$twice]])),'An add with two new rows is not attributable');
same(['oldA',null],$ids(DnsSequence::correlate('example.com',$current,[$a,$added],[['input'=>['delta'=>$del],'before'=>['state'=>'complete','records'=>[$a]],'after'=>$current]])),'Only a confirmed add is reused');
echo "DNS sequence planning and unique readback passed\n";
