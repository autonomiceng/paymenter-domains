<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Identity;
use App\Admin\Resources\InvoiceResource\Pages\EditInvoice;
use App\Admin\Resources\OrderResource\Pages\CreateOrder;
use App\Admin\Resources\ProductResource\Pages\EditProduct;
use App\Admin\Resources\InvoiceResource\RelationManagers\TransactionsRelationManager;
use App\Admin\Resources\ServiceResource\Pages\EditService;
use App\Models\{Invoice,Plan,Service};
use Illuminate\Database\Eloquent\Model;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\{Cancel,Halt};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\{Admin\Pages\WhatYouSell, Staff\Access\Staff, Staff\Holdings\StaffHoldingReview};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionRetirement;
use Paymenter\Extensions\Servers\Domains\Staff\Access\StaffGrants;

/** UI-only adapter at an already-refused write; other writers keep their original exception. */
final class NativeServiceRefusal
{
    public const CLOSED_INVOICE='Invoice stays cancelled';
    /** Tells staff why Paid did not stick. It only reports: a payment webhook saves the same way and has no page. */
    public static function notifyClosedInvoice(Invoice $record): void
    {
        if(self::missing()!==null){return;}
        $page=Livewire::current();
        $open=$page instanceof EditInvoice?$page->getRecord():($page instanceof TransactionsRelationManager?$page->getOwnerRecord():null);
        // One staff action can save the invoice more than once, as a payment that clears the balance does.
        $key = 'domains.closed_invoice_notice.'.(int)$record->getKey();
        if(!$open?->is($record)||request()->attributes->get($key)){return;}
        request()->attributes->set($key,true);
        Notification::make()->warning()->title(self::CLOSED_INVOICE)->body('This domain order is closed. '.StaffGrants::step('Check the payment return on the Domains page.',Staff::VIEW))->send();
    }
    public static function notify(Service $record,string $operation,string $reason='identity'): void
    {
        if(self::missing()!==null||!(($page=Livewire::current()) instanceof EditService)||!$page->getRecord()->is($record)){return;}
        $action=$page->getMountedAction();
        if(($operation==='delete'&&$action?->getName()!=='delete')||($operation==='save'&&$action!==null)
            ||!in_array($operation,['save','delete'],true)){return;}
        logger()->warning('Managed domain native service change refused.',['service_id'=>$record->getRawOriginal('id'),'operation'=>$operation,'reason'=>$reason]);
        [$title,$message]=match(true){
            $operation==='delete'=>['Service could not be deleted','Managed domain services are retained. '
                .StaffGrants::step('Turn off auto-renew on the Domains page.',Staff::VIEW,'admin.domains.manage',StaffHoldingReview::permission('stop')).' Or '
                .lcfirst(StaffGrants::step('Cancel an unpaid order there.',Staff::VIEW,'admin.domains.manage',AcquisitionRetirement::PERMISSION))],
            $reason==='price'=>['Price change refused','Domain prices cannot be changed here. They follow TLD prices, and the next renewal invoice uses the price on its issue date. This service was not saved.'],
            default=>['Service change refused','Product, plan, user, quantity, currency and coupon are fixed for managed domains. This service was not saved.'],
        };
        Notification::make()->danger()->title($title)->body($message)->send();
        if($operation==='delete'){throw (new Cancel)->rollBackDatabaseTransaction();}
        throw new Halt;
    }
    /** The new order page says why the order was refused; other writers keep the exception. */
    public static function notifyOrder(string $message): void
    {
        if(self::missing()!==null||!Livewire::current() instanceof CreateOrder){return;}
        Notification::make()->danger()->title('The order was not created')->body($message)->send();
        throw (new Halt)->rollBackDatabaseTransaction();
    }
    /** The product editor says why a domain price did not save; other writers keep the exception. */
    public static function notifyCataloguePrice(string $message): void
    {
        self::productPage('Price change refused',$message);
    }
    /** The product editor names the fixed domain product or plan setting staff changed; other writers keep the exception. */
    public static function notifyProduct(Model $record,bool $deleting=false): void
    {
        $plan=$record instanceof Plan;
        $fields=$plan?['type'=>'Type','billing_period'=>'Time Interval','billing_unit'=>'Billing period']
            :['server_id'=>'Server','slug'=>'Slug','allow_quantity'=>'Allow quantity','hidden'=>'Hide product'];
        $changed=array_intersect_key($fields,$record->getDirty())?:$fields;
        $stopSelling='To stop selling, '.lcfirst(WhatYouSell::editStep('Tick the TLD in TLDs & pricing and use Edit selected.'));
        if($deleting){
            self::productPage($plan?'Product change refused':'Product could not be deleted',
                ($plan?'Domain plans are kept. ':'Domain products are kept. ').$stopSelling,!$plan);
            return;
        }
        $names=count($changed)>1?implode(', ',array_slice($changed,0,-1)).' and '.end($changed):reset($changed);
        self::productPage('Product change refused',$names.' can’t change on a domain '.($plan?'plan':'product').'. Set '.(count($changed)>1?'them':'it')
            .' back to save your other changes.'.(isset($changed['hidden'])?' '.$stopSelling:''));
    }
    private static function productPage(string $title,string $message,bool $cancel=false): void
    {
        if(self::missing()!==null||!class_exists(EditProduct::class)||!Livewire::current() instanceof EditProduct){return;}
        Notification::make()->danger()->title($title)->body($message)->send();
        throw ($cancel?new Cancel:new Halt)->rollBackDatabaseTransaction();
    }
    public static function missing(): ?string
    {
        foreach([\Livewire\LivewireManager::class=>'current',EditService::class=>'getMountedAction',EditInvoice::class=>'getRecord',
            TransactionsRelationManager::class=>'getOwnerRecord',Notification::class=>'make'] as $class=>$method){if(!class_exists($class)||!method_exists($class,$method)){return $class.'::'.$method;}}
        foreach([Halt::class,Cancel::class] as $class){if(!class_exists($class)){return $class;}}
        return null;
    }
}
