<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Actions;
use Filament\Actions\Action;
use Filament\Schemas\Schema;
use Filament\Forms\Components\Checkbox;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\DomainObservation;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;
use Filament\Forms\Components\{Hidden,Repeater,Select,TextInput,Textarea};
use Filament\Schemas\Components\{Grid,Text};
use Filament\Notifications\Notification;
use Filament\Support\Enums\Alignment;
use Filament\Schemas\Components\Utilities\{Get,Set};
use Illuminate\Support\Facades\{Auth,Log};
use Illuminate\Support\HtmlString;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain};
use Paymenter\Extensions\Servers\Domains\Management\Records\{DnsRecord,OwnerRecords};
use Paymenter\Extensions\Servers\Domains\Money\Native\HoldingNativeLocks;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\{DomainStateInputs, OwnedDomains};
use Paymenter\Extensions\Servers\Domains\Management\Contacts\{AuthCodeRecipient, ContactDetails, ContactValidation, PhoneNumber};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{LoginRefused, ReadDeferred, RegistrarDown};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{
    DomainManagement, ManagementForms, ManagementProgress, OwnerFormStale, OwnerFormValidation, OwnerNameservers,
};
use Paymenter\Extensions\Servers\Domains\Presentation\{DnsPage,DsState};
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{AccountChecklist, RegistrarFacts};
/** Staff edits on the domain page: the owner's form path and every check it runs, credited to the staff member. */
final class DomainEditActions
{
    public const CONTACT=['first_name'=>'First name','last_name'=>'Last name','organization_name'=>'Organization','address1'=>'Address','address2'=>'Address line 2','city'=>'City',
        'state_province'=>'State or province','postal_code'=>'Postal code','country'=>'Country code','email_address'=>'Email','phone'=>'Phone'];
    /** The hold with no known cause. */
    public const HELD="Changes are on hold right now. Reload this page. If it keeps happening, check the alerts on this page.";
    /** Engine refusals => why, and what to do. Unknown refusals get the generic line. */
    private const FAILURES=[
        HoldingNativeLocks::OPEN_LIMIT=>HoldingNativeLocks::OPEN_LIMIT,
        DomainManagement::PRIOR_UNRESOLVED=>'Another change is still running. Check History, then try again.',
        DomainManagement::LIFECYCLE_HELD=>'This domain or its service is not active, or Registrar requests are off. Fix that, then try again.',
        DomainManagement::PERMISSION_REQUIRED=>"You don't have permission to change domains.",
        ManagementForms::RECORDS_REQUIRED=>OwnerFormStale::AGAIN,
        OwnerRecords::FULL=>OwnerRecords::FULL,
        DsState::REMOVE=>DsState::REMOVE_STAFF,
        DsState::UNREAD=>DsState::UNREAD_STAFF,
        DsState::UNSIGNED=>DsState::UNSIGNED,
        OwnerFormStale::REFUSAL=>OwnerFormStale::AGAIN,
        \Paymenter\Extensions\Servers\Domains\Contracts\ManagementProtocol::DNS_CHANGED=>'The records changed at the registrar, so nothing was sent. Reload the page and try again.',
        DomainManagement::UNSUPPORTED=>"This registrar doesn't support this change.",
    ];
    /** @return array{rows:array<string,list<Action>>,autoPay?:?bool,reads?:DomainStateInputs,authCode:bool,authCodeRoute?:?string,held:?string,note:string|HtmlString|null,request:?int} Edits by Registration row, why none can run now as plain words and as the section note, and the request behind that when one is. autoPay: the owner page's answer, absent when that page wasn't read. reads: that page's reader, for the facts and Activity beside it. authCodeRoute: where that page says the code goes, read once for the row and the dialog. */
    public static function for(Domain $d, bool $editor = false): array
    {
        if (!Staff::can('admin.domains.manage')) { return ['rows'=>[],'authCode'=>false,'held'=>null,'note'=>null,'request'=>null]; }
        try { $page=app(OwnedDomains::class)->present($d,in:$reads=DomainStateInputs::one($d)); }
        catch (\Throwable $error) { Log::warning('Domains staff edit forms failed.',['domain_id'=>$d->id,'exception_class'=>$error::class]);
            $held="Changes can't load right now. Reload this page. If it keeps happening, check the alerts on this page."; return ['rows'=>[],'authCode'=>false,'held'=>$held,'note'=>$held,'request'=>null]; }
        $m=$page->management; $rows=[];
        if (!empty($m['contacts']['actions'])) { $rows['Contacts']=self::contacts($d,$m['contacts'],$editor); }
        if (isset($m['nameservers']['actions']['nameservers'])) { $rows['Nameservers']=[self::nameservers($d,$m['nameservers'])]; }
        if (isset($m['lock']['actions']['lock'])) { $rows['Transfer lock']=[self::lock($d,$m['lock']['state'])]; }
        $private=$m['privacy']['state']??null;
        if (is_bool($private) && isset($m['privacy']['actions'][$toggle=$private?'privacy_disable':'privacy_enable'])) {
            $rows['WHOIS privacy']=[self::edit($d,$toggle,self::lockLabel($private),$private?'Turn off WHOIS privacy?':'Turn on WHOIS privacy?',[],fn(array $data)=>[],$private?'The customer’s contact details may become public.':null,submit:self::lockLabel($private))];
        }
        $records=[];$saved=$m['dns']['saved']??false;
        $readOnOpen=$saved && Profiles::of($d->registrar_key)?->readsSavedDnsOnEdit;
        foreach (['dns','srv'] as $kind) {
            if (empty($m[$kind]['blocked']) && isset($m[$kind]['actions'][$kind]) && (isset($m[$kind]['records']) || $readOnOpen)) {
                $records[]=self::records($d,$kind,$records?'Edit SRV':'Edit',$m[$kind]+['saved'=>$saved],$readOnOpen);
            }
        }
        // One button on the row: SRV records open from inside its dialog.
        if (!$editor && isset($records[1])) { $records[0]->extraModalFooterActions([array_pop($records)->cancelParentActions()]); }
        if ($records) { $rows['DNS records']=$records; }
        $email = $m['auth_code_email'] ?? [];
        $recipient = $email['recipient'] ?? null;
        $digest = $email['digest'] ?? null;
        $route = $email['route'] ?? null;
        if (isset($email['confirmEmail'])) {
            $address = AuthCodeRecipient::for($d)->staffAddress();
            $recipient = $address ? OwnedDomains::authCodeRoute($address) : 'Use Sync now to read the contact email.';
            if ($address) {
                $digest = AuthCodeRecipient::digest($address);
                $route = OwnedDomains::authCodeSender($d)." emails it to $address. We can't tell if that address is the customer's, so ask them first. Whoever gets the code can move the domain.";
            }
        }
        if (!empty($email['actions']) && $digest) {
            $rows['Email auth code'] = [self::edit($d, 'auth_code_email', 'Email code', 'Email the auth code?',
                [Hidden::make('recipient_digest')], fn(array $data) => $data, $route, submit:'Email code',
                bound:['recipient_digest'=>$digest])];
        }
        $progress=ManagementProgress::for($d);
        foreach (DomainDecisions::CHANGES as $label=>$setting) {
            if (($progress[$setting]['pending']??false)||$setting==='dns'&&($progress['nameservers']['pending']??false)) { unset($rows[$label]); }
        }
        return ['rows'=>$rows,'autoPay'=>['covers'=>$page->autoPayCovers,'paused'=>$page->invoiceLink['auto_pay_paused']??false],'reads'=>$reads,'authCode'=>app(OwnedDomains::class)->offersAuthCode($d),'authCodeRoute'=>$recipient,
            'needsEmail'=>!$digest && $recipient !== null, 'differentEmail'=>$m['contacts']['differentEmail'] ?? null,
            ...($page->changesUnavailable?self::held($d,$page->changesRefused):['held'=>null,'note'=>null,'request'=>null])];
    }
    /** @return array{held:string,note:string|HtmlString|null,request:?int,first:?string,paused?:string} what is really in the way, from the engine's own refusal; a request is named only when one is.
     * paused: said above the rows when they give the step themselves. first: the step that comes before any edit, for rows whose own words point at a blocked button. */
    public static function held(Domain $d, int|string|null $refused): array
    {
        $plain=static fn(string $held,?int $request=null,?string $first=null)=>['held'=>$held,'note'=>$held,'request'=>$request,'first'=>$first];
        return match(true) {
            \Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalStop::policy($d)===null=>$plain(DomainDecisions::UNREADABLE),
            // The page's notice says this one. With no account there is no switch to turn on.
            !is_int($refused)&&DomainDecisions::account($d)===null=>[...$plain(DomainDecisions::NO_ACCOUNT),'note'=>null],
            !is_int($refused)&&!Account::page((int)$d->server_id)?->processing_enabled=>[...$plain('Registrar requests are off for this account. Turn them on in Registrars.',first:'Registrar requests are off. Turn them on in Registrars'),'note'=>null,'paused'=>'Turn Registrar requests on to make changes.'],
            (bool)($d->renewal_policy['automatic_spend_paused']??false)=>$plain('Changes are on hold: orders are paused for this domain. Check the alerts on this page.'),
            $refused===DomainManagement::SWITCH_OFF=>$plain(ucfirst(AccountChecklist::SITE_PAUSES['setup'][0]).'. '.ucfirst(AccountChecklist::SITE_PAUSES['setup'][1]).'.'),
            is_int($refused)=>$plain('On hold until request #'.$refused.' is checked.',$refused,'Wait until request #'.$refused.' is checked'),
            default=>$plain(self::FAILURES[$refused]??self::HELD),
        };
    }
    private static function nameservers(Domain $d, array $m): Action
    {
        return self::edit($d,'nameservers','Edit','Edit nameservers',[
            Textarea::make('nameservers')->label('Nameservers')->rows(max(4, min(6, count($m['current'] ?? []))))->live(debounce:500)
                ->helperText(fn(Get $get)=>'2 to '.$m['max'].', one per line.'.($m['defaults']?'':' No site defaults are set.')
                    .(($m['glueByHost']??false)&&OwnerNameservers::under($d->domain,$get('nameservers'))?' '.OwnerNameservers::GLUE_FIRST:''))
                ->hintActions($m['defaults']?[Action::make('fill_site_default_nameservers')->label('Use site defaults')
                    ->action(fn(Set $set)=>$set('nameservers',implode("\n",$m['defaultServers'])))]:[])],
            fn(array $data)=>['nameservers'=>(string)($data['nameservers']??'')],
            new HtmlString(e($d->domain.' at '.$m['registrar']).'<br>'.e(($m['risk']??ManagementForms::NAMESERVERS_RISK)===ManagementForms::NAMESERVERS_RISK?'If the new nameservers aren’t set up, the customer’s website and email will stop working.':$m['risk'])),['nameservers'=>implode("\n",$m['current']??[])])
            ->modalFooterActionsAlignment(Alignment::End);
    }
    /** An unknown state needs a choice; a known one has only one next step. */
    /** The lock button names its one step, as the button that confirms it does; with the state unread it is Change. A blocked button reads the same. */
    public static function lockLabel(?bool $state): string
    { return $state===null?'Change':($state?'Turn off':'Turn on'); }
    private static function lock(Domain $d, ?bool $state): Action
    {
        $form=[$state===null?Select::make('locked')->label('Transfer lock')->options(['1'=>'On','0'=>'Off'])->required():Hidden::make('locked'),Hidden::make('opened')];
        return self::edit($d,'lock',self::lockLabel($state),$state===false?'Turn on transfer lock?':'Turn off transfer lock?',$form,
            fn(array $data)=>['locked'=>(string)($data['locked']??'')],$state===false?null:ManagementForms::lockRisk($d->domain),$state===null?[]:['locked'=>$state?'0':'1'],$state===null?'Save':self::lockLabel($state),bound:['opened'=>json_encode($state)]);
    }
    /** @return list<Action> One save freezes all contact steps for either registrar. */
    private static function contacts(Domain $d, array $m, bool $editor): array
    {
        if (!isset($m['actions']['contacts'])) { return []; }
        $observed=\Paymenter\Extensions\Servers\Domains\Management\Contacts\SavedContacts::incompleteContacts($d);
        $form=array_map(fn(string $field)=>TextInput::make($field)->label(self::CONTACT[$field])->maxLength($field==='phone'?PhoneNumber::TYPED_LIMIT:$m['limits'][$field]),array_keys($m['limits']));
        if ($editor) {
            $fields=array_combine(array_keys($m['limits']),$form);
            $owner=array_intersect_key($fields,array_flip(['first_name','last_name','organization_name','email_address']));
            $address=array_diff_key($fields,$owner);
            foreach (['organization_name','email_address','address1','address2','phone'] as $wide) { $fields[$wide]?->columnSpanFull(); }
            $form=[
                Text::make(new HtmlString('<h2 class="domains-contact-heading">Owner</h2>')), Text::make('Used for every contact on this domain.'),
                Grid::make(['default'=>2])->schema(array_values($owner)),
                Text::make($m['risk']), Text::make(new HtmlString('<h2 class="domains-contact-heading domains-contact-address">Phone and address</h2>')),
                Grid::make(['default'=>2])->schema([$address['phone'],...array_values(array_diff_key($address,['phone'=>true]))]),
            ];
        }
        return [self::edit($d,'contacts','Edit','Edit contacts',[...$form,Hidden::make('opened_contacts_digest'),Hidden::make('opened_owner_digest')],
            fn(array $data)=>['role'=>'all','contact'=>array_map(fn($value)=>(string)($value??''),array_intersect_key($data,$m['limits']))],
            'Used for every contact on this domain. '.$m['risk'],
            self::contactFill($observed['owner']??$m['saved'],$m['limits']),'Save',
            bound:['opened_contacts_digest'=>$m['digest'],'opened_owner_digest'=>\Paymenter\Extensions\Servers\Domains\Management\Contacts\SavedContacts::observedDigest($observed)])];
    }
    /** The saved details, with the phone as people write it, as on the customer form. Saving it stores the same value. */
    private static function contactFill(array $saved, array $limits): array
    {
        $fill=array_intersect_key($saved,$limits);
        if (is_string($fill['phone']??null)) { $fill['phone']=ContactDetails::readablePhone($fill['phone'],is_string($saved['country']??null)?$saved['country']:''); }
        return $fill;
    }
    private static function records(Domain $d, string $kind, string $label, array $m, bool $readOnOpen): Action
    {
        // The same fields, words and checks as the customer's page (DnsRecord); each type shows its own.
        $types=$kind==='srv'?['SRV']:array_values(array_diff($m['types'],(Profiles::of($d->registrar_key)?->separateSrv??true)?['SRV']:[]));
        $uses=[];foreach ($types as $type) { foreach (DnsRecord::fields($type) as $field=>[$name]) { $uses[$field]??=[$field==='value'?'Value':$name,[]];$uses[$field][1][]=$type; } }
        $span=['lg'=>3];
        $fields=[Select::make('type')->columnSpan($span)->label('Type')->options(array_combine($types,array_map(fn($type)=>DnsRecord::TYPES[$type][0],$types)))->default($types[0])->selectablePlaceholder(false)->live()];
        foreach ($uses as $field=>[$name,$shown]) {
            if (isset(DnsRecord::CHOICES[$field])) { continue; }
            if ($field==='value' && isset($uses['flags'])) {
                $choices=[];
                foreach (DnsRecord::CHOICES as $key=>$options) { $choices[]=Select::make($key)->label($uses[$key][0])->options($options)->default(DnsRecord::blank('CAA')[$key])->selectablePlaceholder(false); }
                $fields[]=Grid::make(['default'=>2])->columnSpan(['lg'=>6])->schema($choices)->visible(fn(Get $get)=>$get('type')==='CAA');
            }
            $input=TextInput::make($field)->label($name)->default(DnsRecord::blank('SRV')[$field])->visible(fn(Get $get)=>in_array($get('type'),$shown,true));
            $fields[]=$input->columnSpan(match($field) {
                'value'=>fn(Get $get)=>['lg'=>match($get('type')) { 'TXT','CAA','SRV'=>12, 'MX'=>4, default=>6 }],
                'priority'=>['lg'=>2], default=>$span,
            });
        }
        // A row's source is its place in the saved list, so the registrar's record ids stay server-side.
        $formRows=static fn(array $list)=>array_map(fn(array $row,int $i)=>[...DnsRecord::row($row),'_source'=>(string)$i],$list,array_keys($list));
        $rows=$formRows($m['records']??[]);
        $records=Repeater::make('records')->hiddenLabel()->schema([...$fields,Hidden::make('_source')])->columns(['lg'=>12])->defaultItems(0)->maxItems(50)->reorderable(false)->addActionLabel('Add record')->addActionAlignment(Alignment::Start);
        $records->collapsible()->collapsed(fn(Schema $item)=>isset($item->getRawState()['_source']))
            ->collapseAllAction(fn(Action $action)=>$action->hidden())
            ->expandAllAction(fn(Action $action)=>$action->hidden())
            ->itemLabel(static function(array $state): string|HtmlString {
                if (!isset($state['type'])) { return ''; }
                $row=array_map(static fn($v)=>$v??'',$state)+['service'=>'','protocol'=>'','name'=>'','value'=>'','priority'=>'','weight'=>'','port'=>'','flags'=>'','tag'=>''];
                [$value,$note]=DnsPage::value($row);
                $name=DnsRecord::owner($row);
                return new HtmlString('<span>'.e($row['type']).'</span><span>'.e($name===''?'@':$name).'</span><span>'.e($value.($note?', '.lcfirst($note):'')).'</span>');
            })->live(onBlur:true)
            ->expandAction(fn(Action $action)=>$action->link()->icon(null)->label('Edit'))
            ->collapseAction(fn(Action $action)=>$action->link()->icon(null)->label('Done'));
        $saved=static fn(array $arguments,Repeater $component)=>$rows[$component->getRawState()[$arguments['item']]['_source']??'']??null;
        $isCaa=fn(array $arguments,Repeater $component)=>($saved($arguments,$component)['type']??null)==='CAA';
        $records->deleteAction(fn(Action $action)=>$action->link()->icon(null)->modal($isCaa)->modalWidth('md')->modalFooterActionsAlignment(Alignment::End)
            ->label(fn(array $arguments,Repeater $component)=>$isCaa($arguments,$component)?'Delete':'Remove')
            ->modalHeading(fn(array $arguments,Repeater $component)=>DnsPage::question($saved($arguments,$component),$d->domain))
            ->modalDescription(fn(array $arguments,Repeater $component)=>DnsPage::value($saved($arguments,$component))[0])->modalSubmitActionLabel('Delete'));
        $fixed=array_map(fn($r)=>Text::make($r['name'].' CAA '.DnsPage::value(DnsRecord::row($r))[0]),$m['fixed']??[]);
        $readOnly=static fn(Get $get)=>filled($get('unsupported'));
        if ($readOnOpen && $kind==='dns') {
            $records->hidden(fn(Get $get)=>!filled($get('preimage_digest')) || $readOnly($get));
            $fixed[] = Hidden::make('unsupported');
            $fixed[] = Text::make(fn(Get $get)=>$get('unsupported'))->visible($readOnly);
            $fixed[] = Checkbox::make('remove_unsupported')->label(OwnerRecords::REMOVE)->visible($readOnly)->accepted();
        }
        $action=self::edit($d,$kind,$label,$m['label'],[$records,...$fixed,Hidden::make('preimage_digest')],
            fn(array $data)=>['records'=>array_map(fn(array $row)=>array_map(fn($value)=>(string)($value??''),$row),array_values($data['records']??[])),
                'remove_unsupported'=>!empty($data['remove_unsupported'])?'1':'0','preimage_digest'=>$data['preimage_digest']],
            ($m['saved']?OwnerRecords::SAVED_EFFECT.' ':'').'Saving replaces the domain’s records with this list. A missing or wrong record can stop the customer’s website or email.',['records'=>$rows],modal:'5xl',bound:['preimage_digest'=>$m['digest']??null])->modalFooterActionsAlignment(Alignment::End);
        if (!$readOnOpen) { return $action; }
        return $action->mountUsing(function(Schema $schema,Action $action)use($d,$kind,$formRows){
            try {
                app(DomainObservation::class)->savedDns($d,CallConsumer::StaffManagement);
                $lists=OwnerRecords::forDomain($d);
                if (!isset($lists['dns']) && !isset($lists['srv'])) { throw new \DomainException; }
            } catch (\Throwable) {
                Notification::make()->warning()->title(OwnerRecords::SAVED_UNAVAILABLE)->send();
                $action->cancel();
            }
            if (!isset($lists['dns']) && $kind==='dns') {
                $action->modalDescription(OwnerRecords::HOSTS_UNREAD)->modalSubmitAction(false);
                $schema->fill([]);
                return;
            }
            if (!isset($lists['srv'])) {
                Notification::make()->warning()->title('We couldn’t read SRV records. Try again later.')->send();
                if ($kind==='srv') { $action->cancel(); }
            }
            $all=$formRows($lists[$kind]);$unsupported=null;
            if (array_column($all,'unsupported')) {
                $unsupported=implode(' · ',array_map(fn($row)=>(DnsRecord::owner($row)?:'@').' '.$row['type'].' '.$row['value'].(!empty($row['unsupported'])?' (unsupported)':''),$all));
            }
            $schema->fill(['records'=>$all,'unsupported'=>$unsupported,'preimage_digest'=>$lists[$kind.'_digest'],'_nonce'=>bin2hex(random_bytes(32))]);
        });
    }
    /** The form holds everything fixed at open, because this action rebuilds from current state at save. Bound fields must still match at save. A replayed save finds its request first, so a finished form returns it instead of a stale refusal. */
    private static function edit(Domain $d, string $name, string $label, string $heading, array $form, \Closure $input, string|HtmlString|null $risk, array $fill=[], string $submit='Save', string $modal='lg', array $bound=[]): Action
    {
        return Action::make('edit_'.$name)->label($label)->link()->modalHeading($heading)->modalDescription($risk)->modalWidth($modal)->modalSubmitActionLabel($submit)
            ->fillForm(fn()=>[...$fill,...$bound,'_nonce'=>bin2hex(random_bytes(32))])->schema([...$form,Hidden::make('_nonce')])->action(function(array $data,Action $action)use($d,$name,$input,$bound):void {
                $p=[];
                try {
                    // The key covers what was typed, so a retry of this exact save finds its request and an edited form is a new one.
                    $key=hash('sha256',json_encode($data,JSON_THROW_ON_ERROR)); unset($data['_nonce']);
                    $actor=Auth::user(); if (!$actor instanceof \App\Models\User) { throw new \DomainException(DomainManagement::PERMISSION_REQUIRED); }
                    if (!ManagementForms::accepted($actor,$d,$name,$key)) {
                        if (array_diff_assoc($bound,$data)) { throw new \DomainException(ManagementForms::RECORDS_REQUIRED); }
                        $p=$input($data);
                        app(ManagementForms::class)->submit($actor,$d->fresh(),$name,[...$p,'confirmed'=>'1'],$key,
                            contactsDigest:$data['opened_contacts_digest']??null,observedDigest:$data['opened_owner_digest']??null);
                    }
                    Notification::make()->info()->title(ManagementForms::REQUESTED)->send();
                } catch (\Throwable $error) {
                    Notification::make()->danger()->title("Couldn't save this change")->body(self::failure($d,$name,$p,$error))->send();
                    $action->halt();
                }
            });
    }
    private static function failure(Domain $d, string $name, #[\SensitiveParameter] array $p, \Throwable $error): string
    {
        if ($error instanceof LoginRefused) { return RegistrarFacts::refusedLoginHelp((int) $d->server_id); }
        if ($error instanceof RegistrarDown) { return RegistrarFacts::notAnsweringHelp((int) $d->server_id,'change'); }
        if ($error instanceof ReadDeferred) { return ManagementForms::REGISTRAR_BUSY; }
        if ($error instanceof ContactValidation) { $error=OwnerFormValidation::contact($error); }
        if ($error instanceof OwnerFormValidation) {
            $messages=$error->messages($d->domain,$p,$d->registrar_key);
            foreach ($messages as $field=>&$text) { $text=self::FAILURES[$text]??$text; if (preg_match('/\.records\.(\d+)\./',$field,$m)) { $text='Record '.($m[1]+1).': '.$text; } } unset($text);
            return implode(' ',array_unique($messages));
        }
        if ($error instanceof \DomainException&&isset(self::FAILURES[$error->getMessage()])) { return self::FAILURES[$error->getMessage()]; }
        Log::warning('Domains staff edit failed.',['domain_id'=>$d->id,'action'=>$name,'exception_class'=>$error::class]);
        return 'Reload the page and try again. If it keeps happening, check History for this request.';
    }
}
