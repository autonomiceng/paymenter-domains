<?php
// Native render-local TLD grants regressions; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';require __DIR__.'/Support/staff-tlds.php';
use Illuminate\Support\Facades\{Auth,DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\TldResource\Pages\ListTlds;
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TldFacts;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Models\Price;
extract(commerceFixture());tldPanel();Carbon\Carbon::setTestNow($now);
$t=$tlds[0];$viewer=staffUser([Staff::VIEW,Staff::COSTS])->load('role');Auth::setUser($viewer);
$page=Livewire::actingAs($viewer)->test(ListTlds::class)->filterTable('server_id',$t->server_id)->assertCountTableRecords(1);
$page->assertTableColumnVisible('cost')->assertSee('$8.00');
expect(!str_contains(json_encode($page->snapshot),'StaffGrants'),'TLD grants never enter public component data');
DB::table('roles')->where('id',$viewer->role_id)->update(['permissions'=>json_encode([Staff::VIEW])]);
$page->call('$refresh')->assertSuccessful()->assertTableColumnHidden('cost')->assertDontSee('$8.00');
expect(!isset(TldFacts::prices($t)[0]['cost']),'Default TLD reader checks fresh cost grants');
DB::table('roles')->where('id',$viewer->role_id)->update(['permissions'=>'[]']);$page->call('$refresh')->assertForbidden();
same([Staff::VIEW,Staff::COSTS],$viewer->role->permissions,'TLD acting user retains a deliberately stale loaded role');
try{TldFacts::prices($t);expect(false,'Default TLD reader requires fresh view');}
catch(Symfony\Component\HttpKernel\Exception\HttpException $e){same(403,$e->getStatusCode(),'Revoked default TLD read denied');}
echo "Native TLD cost grants and next-request revocation passed.\n";
$nativeSuccessful=true;
