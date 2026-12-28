<?php
// Staff DNS forms keep the list they opened on, and a retried finished form returns its request.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/staff-domain-edits.php';
use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\DomainObservation;
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementForms;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
// A DNS form keeps the list it opened on, and retrying a finished form returns its request.
$state->ns=['dns1.name-services.com','dns2.name-services.com'];$observation->nameservers=$state->ns;
$add=['name'=>'www','type'=>'A','value'=>'8.8.4.4'];
$state->dns=[['name'=>'www','type'=>'A','address'=>'8.8.4.4','mx_pref'=>10]];
$state->srv=[['service'=>'sip','protocol'=>'tcp','priority'=>'1','weight'=>'2','port'=>'5060','target'=>'sip.example.com.']];
$observe=static function(string $message)use($readBindings,$clock,$ports,$d):void{Cache::flush();same('refreshed',(new DomainObservation($readBindings,$clock,new AccountReadBudget($clock),$ports))->run($d->id),$message);};
if (isset($argv[1]) && is_dir($argv[1])) {
    require_once __DIR__.'/Support/panel-render.php';
    require_once __DIR__.'/Support/render-artifacts.php';
    panelTheme(getenv('PAYMENTER_TEST_FIXTURE'));
    $state->dns[]=['name'=>'@','type'=>'MX','address'=>'mail.example.com.','mx_pref'=>10];
    $state->dns[]=['name'=>'_policy','type'=>'TXT','address'=>'v=spf1 mx include:mail.example.com -all','mx_pref'=>10];
    $observe('Read records before the staff edit');
    foreach (['contacts'=>'Contacts','dns'=>'DNS records','nameservers'=>'Nameservers'] as $kind=>$label) {
        $editor=$open($label,$kind);
        $dialog='';
        if ($kind==='nameservers') {
            $editor->call('$refresh');
            $parts=$editor->effects['partials']??[];
            $dialog=$parts['action-modals.0']??$parts['action-modals']??'';
            expect(str_contains($dialog,'<textarea'),'The mounted dialog has its nameserver field');
            $dialog.='<template data-nameservers="'.e($editor->get('mountedActions.0.data.nameservers')).'"></template>';
        }
        writePanelPage($argv[1].'/editor-'.$kind.'.html',$editor,$dialog);
    }
    $nativeSuccessful=true;
    return;
}
$observe('Observe the independent record fixture');
$page=$open('DNS records','dns')->fillForm(['records'=>[['value'=>'8.8.8.8']+$add]]);$state->dns[]=['name'=>'mail','type'=>'A','address'=>'8.8.8.8','mx_pref'=>10];
$observe('A new DNS record is observed');$before=Operation::count();
$page->call('save')->assertNotified(Filament\Notifications\Notification::make()->danger()->title("Couldn't save this change")->body('This changed after you opened it. Reload the page and try again.'));
same($before,Operation::count(),'A stale DNS list queues nothing');
$page=$open('DNS records','dns')->fillForm(['records'=>[['value'=>'8.8.4.8']+$add]]);$replay=clone $page;
$page->call('save')->assertNotified(ManagementForms::REQUESTED);$op=$last('dns');$finish($op);$state->dns[]=['name'=>'late','type'=>'A','address'=>'8.8.8.8','mx_pref'=>10];
$observe('The finished list is read back');
$replay->call('save')->assertNotified(ManagementForms::REQUESTED);same([$before+1,$op->id],[Operation::count(),$last('dns')->id],'The finished form returns its request');
echo "Staff stale record forms and replay boundaries passed.\n";$nativeSuccessful=true;
