<?php
// Enom 444f31c RegistrationSetupController/TransferCodeController/DomainController; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Http\Controllers;
use Illuminate\Http\Request;
use Paymenter\Extensions\Servers\Domains\Http\{FormKeys,RawPost};
use Paymenter\Extensions\Servers\Domains\Presentation\{PrivacyVisibility,StaffTime,TransferNotice};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Offers;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Holding\Retention\DepartureChecks;
use Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactDetails;
use Paymenter\Extensions\Servers\Domains\Management\Records\OwnerRecordDraft;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\{
    AcquisitionSetup, ContactRecovery, NewDomainDns, OwnerSetup,
};
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{
    DomainManagement, ManagementForms, ManagementProgress, OwnerConfirmRequired, OwnerFormValidation, OwnerNameservers, OwnerPorts,
};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalRedemption;
use Paymenter\Extensions\Servers\Domains\Support\UnexpectedError;
/** Owner POST boundary. Never calls a driver write. Contact correction wakes only the existing paid registration. */
final readonly class OwnerActionController
{
    public const CODE_SAVED=TransferNotice::CODE_SAVED;
    public const ACTIONS=['nameservers','contacts','contact_profile','lock','privacy_enable','privacy_disable','privacy_purchase','privacy_renew','auto_renew_off','auth_code_email','dns','srv','ds_add','ds_delete','glue_add','glue_update','glue_delete'];
    public function __construct(private OwnedDomains $owners, private OwnerSetup $setup, private TransferInputs $inputs,
        private DomainManagement $management, private OwnerPorts $ports) {}
    public function code(#[\SensitiveParameter] Request $request,int $domain)
    {
        $query=$request->query->has('transfer_code');
        try { $code=RawPost::body($request)['transfer_code']??null; }
        catch (\DomainException) { $code=null; }
        $request->request->remove('transfer_code'); $request->query->remove('transfer_code');
        if ($request->isJson()) { $request->json()->remove('transfer_code'); }
        $request->session()->forget('_old_input.transfer_code');
        $d=$this->owners->owned($request->user(),$domain); $op=$this->owners->operation($d);
        $context='owner:'.$domain.':code'; FormKeys::verify($request,$context);
        if ($query||!TransferInputs::validCode($code)) {
            return redirect()->route('domains.domains.code',$domain)->withErrors(['transfer_code'=>'Enter a valid auth code.']);
        }
        FormKeys::consume($request,$context);
        try {
            $body=Request::create('/','POST',['transfer_code'=>$code]); $body->setUserResolver(fn()=>$request->user());
            $this->inputs->submitCode($body,$op?->id??0);
            return redirect()->route('domains.domains.show',$domain)->with('domains_status',self::CODE_SAVED);
        } catch (\Throwable $error) { return redirect()->route('domains.domains.code',$domain)->withErrors(['transfer_code'=>UnexpectedError::explain($error,'auth code save',$domain,'We couldn’t save the auth code. Try again.','We couldn’t save your auth code. Try again or contact support.')]); }
    }
    public function setup(Request $request,int $domain)
    {
        return $this->submit($request,$domain,'setup',function()use($request,$domain):void {
            $d=$this->owners->owned($request->user(),$domain);
            $privacy=$request->request->get('privacy','0');
            if (!PrivacyVisibility::SHOWN && $privacy==='1') { throw new OwnerFormValidation(['privacy']); }
            if (!in_array($privacy,['0','1'],true)) { throw new \Paymenter\Extensions\Servers\Domains\Registration\Execution\SetupValidation(['privacy']); }
            $op=$this->owners->operation($d);
            $defaults=$op ? AcquisitionSetup::ownerDefaults($d,$op,NewDomainDns::forOperation($op)) : $d->registrar_key==='enom';
            $servers=OwnerNameservers::parse(($request->request->all()['nameservers']??null),$defaults,$d->registrar_key,$d->domain);
            $this->setup->save($request->user(),$domain,['nameservers'=>$servers,'privacy'=>$privacy==='1']);
        },'Setup saved.');
    }
    public function contacts(Request $request,int $domain)
    {
        return $this->submit($request,$domain,'recovery',function()use($request,$domain):void {
            $op=$this->owners->operation($this->owners->owned($request->user(),$domain));
            $p=$request->request->all();
            if (!is_array($p['contact']??null)) { throw new \Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactValidation(['contact']); }
            if (!in_array($p['save_account']??'0',['0','1'],true)) { throw new \DomainException('Invalid account choice.'); }
            $saved=ContactRecovery::replaceDetails($request->user(),$op?->id??0,$p['contact'],($p['save_account']??'0')==='1');
            if ($saved->action==='register') {
                try { app(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeDispatch::class)->enqueue((int)$saved->id,true); }
                catch (\Throwable) { \Illuminate\Support\Facades\Log::warning('Registration dispatch deferred after contact correction.'); }
            }
        },'Contact details saved.');
    }
    public function manage(Request $request,int $domain,string $action)
    {
        abort_unless(in_array($action,self::ACTIONS,true),404);
        return $this->submit($request,$domain,$action,function($nonce)use($request,$domain,$action):void {
            $d=$this->owners->owned($request->user(),$domain); $p=$request->request->all();
            $contactsDigest=$action==='contacts'&&is_string($p['opened_contacts_digest']??null)?$p['opened_contacts_digest']:null;
            // Like the staff editor, the form carries the saved details it opened on, so a newer save is never overwritten.
            if ($action==='contacts' && !hash_equals(OwnedDomains::contactsFormDigest($d),$contactsDigest??'')) {
                throw new \Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerFormStale;
            }
            if (in_array($action,['dns','srv'],true)) {
                $p=RawPost::body($request);
                // The fixed-field draft uses these same raw records after validation errors.
                $request->request->set('records',$p['records']??[]);
            }
            if ($action==='nameservers' && ($p['fill_site_default']??null)==='1') {
                $servers=\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementNameservers::choice($d,$this->ports)['servers'];
                if (!$servers) { throw new OwnerFormValidation(['nameservers']); }
                unset($p['confirmed']);$request->request->remove('confirmed');
                $p['nameservers']=implode("\n",$servers);
                $request->request->set('nameservers',$p['nameservers']);
            }
            (new ManagementForms($this->management,$this->ports))->submit($request->user(),$d,$action,$p,$nonce,contactsDigest:$contactsDigest);
        });
    }
    private function submit(Request $request,int $domain,string $action,\Closure $work,?string $message=null)
    {
        $owned=$this->owners->owned($request->user(),$domain); $context='owner:'.$domain.':'.$action;
        $nonce=FormKeys::verify($request,$context); FormKeys::consume($request,$context);
        // A saved editor can predate the transfer. Refuse before even asking for a removal confirmation.
        if (in_array($action,['dns','srv'],true) && DepartureChecks::dnsStopped($owned)!==null) {
            return $this->failed($request,$domain,$action,['owner_action'=>DepartureChecks::DNS_SAVE_STOPPED]);
        }
        // Only a restore is possible in redemption. The page says so with its one step, so an old form lands there.
        if (RenewalRedemption::current($owned)) { return redirect()->route('domains.domains.show',$domain); }
        // A change says it is sending on its own row, so the page opens there.
        try { $work($nonce); $page=route('domains.domains.show',$domain); return $message===null?redirect($page.'#'.ManagementProgress::setting($action)):redirect($page)->with('domains_status',$message); }
        catch (OwnerConfirmRequired|OwnerFormValidation $error) {
            $input=$request->request->all();$confirm=$error instanceof OwnerConfirmRequired;
            if (!$confirm && !in_array($action,['dns','srv','ds_add','ds_delete','glue_add','glue_update','glue_delete'],true)) {
                return $this->failed($request,$domain,$action,$error->messages($owned->domain,$input,$owned->registrar_key));
            }
            $view=(new OwnedDomainController($this->owners))->show($request,$domain);
            $view->with('domain',OwnerRecordDraft::apply($view->getData()['domain'],$action,$input,confirm:$confirm));
            if (!$confirm) {
                $messages=in_array($action,['ds_delete','glue_delete'],true)?['owner_action'=>'We couldn’t save this change. Reload the page and try again.']:$error->messages($owned->domain,$input,$owned->registrar_key);
                $view->with('errors',(new \Illuminate\Support\ViewErrorBag)->put('default',new \Illuminate\Support\MessageBag($messages)));
            }
            return response($view,422)->header('Cache-Control','no-store, private');
        } catch (\Paymenter\Extensions\Servers\Domains\Registration\Execution\SetupValidation $error) {
            return $this->failed($request,$domain,$action,array_intersect_key([
                'nameservers'=>Offers::transferKeepsNameservers($owned->registrar_key)&&$this->owners->operation($owned)?->action==='transfer'?'Keep your current nameservers during this transfer. You can change them after the transfer finishes.':'These nameservers cannot be used for this order. Contact support.','privacy'=>'WHOIS privacy isn’t available for this domain.'],array_flip($error->fields)));
        } catch (\Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactValidation $error) {
            $messages=OwnerFormValidation::contact($error)->messages($owned->domain,[],$owned->registrar_key);
            if ($action==='recovery') {
                $view=(new OwnedDomainController($this->owners))->setup($request,$domain);
                $errors=(new \Illuminate\Support\ViewErrorBag)->put('default',new \Illuminate\Support\MessageBag($messages));
                return response($view->with(['recoveryContact'=>$request->request->all()['contact']??[], 'saveAccount'=>($request->request->all()['save_account']??'0')==='1', 'errors'=>$errors]),422)->header('Cache-Control','no-store, private');
            }
            return $this->failed($request,$domain,$action,$messages);
        } catch (\Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerFormStale) {
            // Nothing typed is kept, so Edit opens on the current saved details.
            return redirect()->route('domains.domains.show',$domain)->withErrors(['owner_action'=>\Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerFormStale::MESSAGE]);
        } catch (ReadDeferred) {
            return $this->failed($request,$domain,$action,['owner_action'=>ManagementForms::REGISTRAR_BUSY]);
        } catch (\Throwable $error) {
            $failed=$action==='auth_code_email'?'We couldn’t process your request. Try again or contact support.':UnexpectedError::CUSTOMER;
            $again=$error->getMessage()===ManagementProgress::EMAIL_COOLING?ManagementProgress::for($owned)[$action]['again']??null:null;
            $refused=match(true){$again!==null=>ManagementProgress::EMAIL_AGAIN.StaffTime::at($again).'.',$action==='auth_code_email'=>$failed,
                default=>'We couldn’t save this change. Check the details and try again. If it keeps happening, contact support.'};
            return $this->failed($request,$domain,$action,['owner_action'=>UnexpectedError::explain($error,'customer '.$action,$domain,$refused,$failed)]);
        }
    }
    private function failed(Request $request,int $domain,string $action,array $errors)
    {
        // Never flash arbitrary input, confirmation, intent keys or transfer/authentication secrets.
        $input=[];$p=$request->request->all();
        if (in_array($action,['contacts','contact_profile'],true)) {
            $contact=is_array($p['contact']??null)?$p['contact']:[];$input['contact']=[];
            foreach (ContactDetails::FIELDS as $field) {
                if (array_key_exists($field,$contact) && ($contact[$field]===null || is_string($contact[$field]) && strlen($contact[$field])<=4096)) { $input['contact'][$field]=$contact[$field]??''; }
            }
            if (is_string($p['role']??null) && in_array($p['role'],['all',...ContactDetails::ROLES],true)) { $input['role']=$p['role']; }
        }
        if (in_array($action,['nameservers','setup'],true) && is_string($p['nameservers']??null) && strlen($p['nameservers'])<=4096) { $input['nameservers']=$p['nameservers']; }
        if ($action==='setup' && in_array($p['privacy']??null,['0','1'],true)) { $input['privacy']=$p['privacy']; }
        if ($action==='lock' && in_array($p['locked']??null,['0','1'],true)) { $input['locked']=$p['locked']; }
        $form=route($action==='setup'?'domains.domains.setup-save':'domains.domains.manage',$action==='setup'?[$domain]:[$domain,$action]);
        return redirect()->route($action==='setup'?'domains.domains.setup':'domains.domains.show',$domain)
            ->withErrors($errors)->withInput($input)->with('domains_failed_form',$form);
    }
}
