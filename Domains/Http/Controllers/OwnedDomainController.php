<?php
// Enom 444f31c owned DomainController paths; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Http\Controllers;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Paymenter\Extensions\Servers\Domains\Presentation\{DomainListRow,DomainStatus};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\{DomainStateInputs, DomainSummaries, OwnedDomains};
use Paymenter\Extensions\Servers\Domains\Staff\Access\AccountPageReads;
use Paymenter\Extensions\Servers\Domains\Storefront\Storefront;
/** Owner pages; creation and writes have distinct controllers. */
final readonly class OwnedDomainController
{
    public function __construct(private OwnedDomains $owners) {}
    public function index(Request $request) { return AccountPageReads::during(fn()=>$this->list($request)); }
    private function list(Request $request)
    {
        $raw=$request->query('q');$search=is_string($raw)?trim(substr($raw,0,253)):'';
        // An old link to a status opens the tab that status is under.
        $filter=in_array($request->query('status'),[...DomainStatus::INACTIVE,'inactive'],true)?'inactive':'';
        $sort=in_array($request->query('sort'),['expiry','-expiry','name','-name'],true)?$request->query('sort'):'';
        $perPage=in_array((int)$request->query('per_page'),[25,50,100],true)?(int)$request->query('per_page'):25;
        // One list: registered domains and pending orders. Status depends on the order, renewal stops
        // and expiry, not only the status column, so chips, filters and sorting work on resolved rows.
        $rows=(new DomainSummaries())->listed($request->user(),now('UTC')->getTimestamp());
        $blank=!$rows;
        if ($search!=='') { $rows=array_filter($rows,fn($row)=>str_contains(strtolower($row->name),strtolower($search))); }
        $current=array_filter($rows,DomainListRow::current(...));
        $filterCounts=[''=>count($current),'inactive'=>count($rows)-count($current)];
        $rows=$filter===''?$current:array_diff_key($rows,$current);
        $desc=str_starts_with($sort,'-');$rows=array_values($rows);
        usort($rows,function($a,$b)use($sort,$desc){
            // With no sort chosen, what needs the customer leads and the nearest expiry follows.
            if ($sort===''&&($first=DomainListRow::needsCustomer($b)<=>DomainListRow::needsCustomer($a))) { return $first; }
            if ($sort===''||str_contains($sort,'expiry')) { [$x,$y]=[$a->expiry?substr($a->expiry,0,10):null,$b->expiry?substr($b->expiry,0,10):null];
                if (($x===null)!==($y===null)) { return $x===null?1:-1; }
                if ($x!==$y) { return $desc?strcmp($y,$x):strcmp($x,$y); }
                return strcmp($a->name,$b->name); }
            return $desc?strcmp($b->name,$a->name):strcmp($a->name,$b->name);
        });
        $page=max(1,(int)$request->query('page',1));
        $domains=new LengthAwarePaginator(array_slice($rows,($page-1)*$perPage,$perPage),count($rows),$perPage,$page,['path'=>route('domains.domains.index'),'query'=>array_filter(['q'=>$search,'status'=>$filter,'sort'=>$sort,'per_page'=>$perPage===25?'':$perPage],fn($v)=>$v!=='')]);
        $store=app(Storefront::class);$transfersOffered=$store->hasTransferOffers();
        // A row's Test tag shows only where it differs from the store (Storefront::differs).
        $storeMode=array_filter($domains->items(),static fn($row)=>$row->testEnvironment)?$store->testMode():false;
        return view('domains::index',compact('domains','blank','search','filter','sort','perPage','filterCounts','transfersOffered','storeMode'));
    }
    public function status(Request $request,int $domain)
    {
        $d=$this->owners->owned($request->user(),$domain);
        return response()->json(\Paymenter\Extensions\Servers\Domains\Presentation\DsState::progress($d))->header('Cache-Control','no-store, private');
    }
    public function orderStatus(Request $request,int $domain)
    {
        $holding=$this->owners->owned($request->user(),$domain);
        $state=\Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::orderProgress($this->owners->present($holding,false));
        return response()->json($state)->header('Cache-Control','no-store, private');
    }
    public function show(Request $request,int $domain) { return AccountPageReads::during(fn()=>$this->page($request,$domain,'show')); }
    public function setup(Request $request,int $domain) { return AccountPageReads::during(fn()=>$this->page($request,$domain,'setup')); }
    public function code(Request $request,int $domain) { return AccountPageReads::during(fn()=>$this->page($request,$domain,'code')); }
    private function page(Request $request,int $id,string $page)
    {
        $holding=$this->owners->owned($request->user(),$id);
        $in=DomainStateInputs::one($holding);
        $summary=$page==='show'?(new DomainSummaries())->one($request->user(),$id,now('UTC')->getTimestamp(),$in):null;
        $domain=$this->owners->present($holding,in:$in);
        // A confirmed departure shows its saved record read-only (mocks 02, 02b, 02c); its outcomes lead History.
        $departed=$page==='show'?\Paymenter\Extensions\Servers\Domains\Presentation\DepartedOwnerPage::of($holding,$summary):null;
        if($departed){$domain=new \Paymenter\Extensions\Servers\Domains\Presentation\OwnedDomain(...[...get_object_vars($domain),'progress'=>[...$departed['history'],...$domain->progress]]);}
        $recordFamilies=$holding->status==='active'&&!$domain->setupPending?\Paymenter\Extensions\Servers\Domains\Presentation\RecordFamilies::read($holding,app(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)->now()):null;
        if($recordFamilies){$domain=\Paymenter\Extensions\Servers\Domains\Presentation\RecordFamilies::owner($domain,$recordFamilies);}
        $renewalChoices=isset($domain->renewNow['url'])?$in->choices[$id]:[];
        abort_if($page==='code'&&!isset($domain->actions['code']),404);
        abort_if($page==='setup'&&!isset($domain->actions['setup']),404);
        $keys=[];
        foreach (['setup','recovery','code','renew','auto-renew','keep','cancel-order',...OwnerActionController::ACTIONS] as $action) {
            $keys[$action]=\Paymenter\Extensions\Servers\Domains\Http\FormKeys::issue($request,'owner:'.$id.':'.$action);
        }
        $recoveryContact=\Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactDetails::collect($request->user())['registrant'];
        $recoveryLimits=\Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactDetails::limits($holding->registrar_key);
        $recoveryStateRequired=Profiles::of($holding->registrar_key)?->stateRequired??false;
        $storeMode=$domain->testEnvironment?app(Storefront::class)->testMode():false;
        return view('domains::'.$page,compact('domain','summary','departed','recordFamilies','renewalChoices','keys','recoveryContact','recoveryLimits','recoveryStateRequired','storeMode'));
    }
}
