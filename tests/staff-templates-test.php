<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Native registration DNS templates.
declare(strict_types=1);
require __DIR__.'/Support/staff-templates.php';
use Illuminate\Support\Facades\{Auth,Crypt,DB,Route};
use Livewire\Livewire;
use Filament\Facades\Filament;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\RoutingProfileResource;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\RoutingProfileResource\Pages\{ListConfiguration as ListTemplates,ViewConfiguration as ViewTemplate};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Staff;
use Paymenter\Extensions\Servers\Domains\Models\{DnsTemplate};
use Paymenter\Extensions\Servers\Domains\Management\Records\DnsTemplateWrites as Writes;
use Paymenter\Extensions\Servers\Domains\Presentation\State;
// DNS templates.
$templates=Livewire::actingAs($manager)->test(ListTemplates::class)->assertCanSeeTableRecords([$profile])->assertActionVisible('save');$clean($templates->html(),'DNS templates');staffRowsStandard($templates);
same(['No DNS templates','Add one with Add DNS template.'],[$templates->instance()->getTable()->getEmptyStateHeading(),$templates->instance()->getTable()->getEmptyStateDescription()],'No templates says how to add one');
expect(str_starts_with((string)$templates->instance()->getTitle(),RoutingProfileResource::getNavigationLabel()),'The browser title starts with the open tab');
// the card owns the default, rather than the subheading.
$templates->assertActionHidden('siteDefault');
same(\Paymenter\Extensions\Servers\Domains\Presentation\Plain::On->label(), $column($templates, 'enabled')->record($profile)->getState(), 'The template list shows whether the template is enabled');
$template = Livewire::actingAs($manager)->test(ViewTemplate::class, ['record'=>$profile->id])->assertActionHidden('enable');
same(RoutingProfileResource::getUrl('edit', ['record'=>$profile]), $template->instance()->getAction('save')->getUrl(), 'Edit opens this template');
$off=DB::transaction(fn()=>DnsTemplate::create(['name'=>'Spare template','nameservers'=>['ns1.spare.test'],'edited_by'=>$manager->id,'reason'=>'Synthetic spare']));
$reason = 'Synthetic spare';
$audit = DB::table('domains_events')->where('subject_type','dns_profile')->where('subject_id',$off->id)->where('kind','dns_profile_saved')->sole();
expect(!str_contains($audit->details,$reason),'Audit reason is encrypted'); same($reason,Paymenter\Extensions\Servers\Domains\Audit\Audit::details($audit)['reason'],'Audit preserves reason');
foreach ([$off->fresh()] as $record) {
    $raw = $record->getRawOriginal('reason');
    expect(str_starts_with($raw, 'encrypted:v1:') && !str_contains($raw, $reason), 'Reason is stored as versioned ciphertext in '.$record->getTable());
    same($reason, Crypt::decryptString(substr($raw, strlen('encrypted:v1:'))), 'Raw reason uses application encryption');
    same($reason, $record->reason, 'Model reads the original reason');
    expect(!array_key_exists('reason', $record->toArray()), 'Serialization hides the reason');

    $encrypter = $record::currentEncrypter();
    try {
        $record::encryptUsing(new \Illuminate\Encryption\Encrypter(str_repeat('z', 32), 'AES-256-CBC'));
        $record->fresh()->reason;
        expect(false, 'A wrong key must refuse the encrypted reason');
    } catch (\Illuminate\Contracts\Encryption\DecryptException) {
    } finally {
        $record::encryptUsing($encrypter);
    }
}
$spare=Livewire::actingAs($manager)->test(ViewTemplate::class,['record'=>$off->id]);same('Turn on',$spare->instance()->getAction('enable')->getLabel(),'Turn on template');
$spare->callAction('enable')->assertNotified('DNS template turned on');expect(DnsTemplate::find($off->id)->enabled,'Turn on saves');

$nativeSuccessful=true;echo "Staff DNS templates passed\n";
