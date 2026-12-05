<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/staff-templates.php';
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\RoutingProfileResource\Pages\{ListConfiguration as ListTemplates, EditConfiguration as EditTemplates, ViewConfiguration as ViewTemplates};
use Paymenter\Extensions\Servers\Domains\Models\DnsTemplate;
use Paymenter\Extensions\Servers\Domains\Management\Records\DnsTemplateWrites as Writes;
$count=DnsTemplate::count();
$page=Livewire::actingAs($manager)->test(ListTemplates::class)->mountAction('save');
$page->setActionData(['name'=>'New template','nameservers'=>"ns1.new.test\nnot a host!!"])->callMountedAction()
    ->assertHasActionErrors(['nameservers'])->assertActionMounted('save');same('Line 2: "not a host!!" is not a hostname.',$page->errors()->first('mountedActions.0.data.nameservers'),'The bad line is named under its box');
same("ns1.new.test\nnot a host!!",$page->get('mountedActions.0.data.nameservers'),'The template dialog keeps what was typed');
same($count,DnsTemplate::count(),'A bad line saves nothing');
$page=Livewire::actingAs($manager)->test(ListTemplates::class)->mountAction('save');
$page->setActionData(['name'=>' synthetic  DEFAULTS ','nameservers'=>"ns1.new.test\nns2.new.test"])->callMountedAction()
    ->assertHasActionErrors(['name'])->assertActionMounted('save');same($count,DnsTemplate::count(),'A duplicate name saves nothing');
$refused=false;try{Writes::requireUniqueName('Synthetic defaults');}catch(DomainException){$refused=true;}expect($refused,'The save refuses a duplicate name too');
foreach(["Synthetic\u{200B} defaults","Synthetic defaults\u{200B}","Synthe\u{00AD}tic defaults","Ｓｙｎｔｈｅｔｉｃ　ｄｅｆａｕｌｔｓ"] as $lookalike){
    $refused=false;try{Writes::requireUniqueName($lookalike);}catch(DomainException){$refused=true;}expect($refused,'A look-alike name is refused: '.json_encode($lookalike));
}
Writes::requireUniqueName('Synthetic defaults',(int)$profile->id);
$before=[DnsTemplate::count(),DB::table('domains_events')->count(),$profile->fresh()->getRawOriginal()];
$hosts=implode("\n",array_map(fn($i)=>'ns'.$i.'.new.test',range(1,14)));
foreach([['nameservers',''],['nameservers','   '],['nameservers',$hosts],['nameservers',implode("\n",array_fill(0,101,'ns1.new.test'))],
    ] as [$field,$value]){
    $page=Livewire::actingAs($manager)->test(ListTemplates::class)->mountAction('save');
    $data=['name'=>'Valid new template','nameservers'=>'ns1.new.test',$field=>$value];
    $page->setActionData($data)->callMountedAction()->assertHasActionErrors([$field])->assertActionMounted('save');
    same($value,$page->get('mountedActions.0.data.'.$field),'Refused list input stays in its field');
    same($before,[DnsTemplate::count(),DB::table('domains_events')->count(),$profile->fresh()->getRawOriginal()],'Refused lists change no profile or audit');
}
$writes=new Writes();$revision=Writes::inventoryRevision();
$refused=false;try{$writes->run($manager,0,'save',$revision,'Synthetic duplicate refusal',['name'=>$profile->name,'nameservers'=>'ns1.new.test']);}catch(DomainException){$refused=true;}
expect($refused,'The write refuses a duplicate name');same($before,[DnsTemplate::count(),DB::table('domains_events')->count(),$profile->fresh()->getRawOriginal()],'Duplicate write changes no profile or audit');
$other=DB::transaction(fn()=>DnsTemplate::create(['name'=>'Other template','nameservers'=>['ns1.other.test'],'edited_by'=>$manager->id,'reason'=>'Synthetic other']));
$refused=false;try{Writes::requireUniqueName($other->name,(int)$profile->id);}catch(DomainException){$refused=true;}
expect($refused,'Editing to another template name is refused while excluding the current ID');
Livewire::actingAs($manager)->test(EditTemplates::class,['record'=>$profile->id])
    ->assertSet('data.name',$profile->name)->assertSet('data.nameservers',implode("\n",$profile->nameservers))
    ->set('data.name',$other->name)->call('save')->assertHasErrors(['data.name']);
$duplicates=implode("\n",array_fill(0,100,'NS1.new.test.'));
Livewire::actingAs($manager)->test(ListTemplates::class)->callAction('save',['name'=>'Normalized template','nameservers'=>$duplicates])->assertHasNoActionErrors();
same(['ns1.new.test'],DnsTemplate::where('name','Normalized template')->sole()->nameservers,'Duplicate hostnames normalize exactly as save');
foreach(['rename','delete'] as $change){
    $data=['name'=>'Replay '.$change,'nameservers'=>'ns1.replay.test'];
    $stale=Livewire::actingAs($manager)->test(ListTemplates::class)->mountAction('save')->setActionData($data);
    Livewire::actingAs($manager)->test(ListTemplates::class)->callAction('save',$data)->assertHasNoActionErrors();
    $row=DnsTemplate::where('name',$data['name'])->sole();
    if($change==='rename'){Livewire::actingAs($manager)->test(EditTemplates::class,['record'=>$row->id])->set('data.name','Renamed replay')->call('save');}
    else{Livewire::actingAs($manager)->test(ViewTemplates::class,['record'=>$row->id])->callAction('delete');}
    same(0,DnsTemplate::where('name',$data['name'])->count(),'Original name freed by '.$change);$stale->callMountedAction();
    same(0,DnsTemplate::where('name',$data['name'])->count(),'Stale create cannot recreate after '.$change);
    Livewire::actingAs($manager)->test(ListTemplates::class)->callAction('save',$data)->assertHasNoActionErrors();same(1,DnsTemplate::where('name',$data['name'])->count(),'Fresh create succeeds');
}
$nativeSuccessful=true;echo "Staff template form passed\n";
