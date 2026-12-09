<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Services;
use App\Admin\Resources\InvoiceResource\Pages\EditInvoice;
use App\Admin\Resources\ProductResource\Pages\EditProduct;
use App\Admin\Resources\InvoiceResource\RelationManagers\TransactionsRelationManager;
use App\Admin\Resources\ServiceResource\Pages\EditService;
use App\Models\{Invoice,Service};
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\{Cancel,Halt};
use Livewire\Livewire;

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
        Notification::make()->warning()->title(self::CLOSED_INVOICE)->body("This domain order is closed. Check the payment return on the Domains page.")->send();
    }
    public static function notify(Service $record,string $operation,string $reason='identity'): void
    {
        if(self::missing()!==null||!(($page=Livewire::current()) instanceof EditService)||!$page->getRecord()->is($record)){return;}
        $action=$page->getMountedAction();
        if(($operation==='delete'&&$action?->getName()!=='delete')||($operation==='save'&&$action!==null)
            ||!in_array($operation,['save','delete'],true)){return;}
        logger()->warning('Managed domain native service change refused.',['service_id'=>$record->getRawOriginal('id'),'operation'=>$operation,'reason'=>$reason]);
        [$title,$message]=match(true){
            $operation==='delete'=>['Service could not be deleted','Managed domain services are retained. To stop renewal or retire an unpaid order, use the Domains page.'],
            $reason==='price'=>['Price change refused','Domain prices cannot be changed here. They follow TLD prices, and the next renewal invoice uses the price on its issue date. This service was not saved.'],
            default=>['Service change refused','Product, plan, user, quantity, currency and coupon are fixed for managed domains. This service was not saved.'],
        };
        Notification::make()->danger()->title($title)->body($message)->send();
        if($operation==='delete'){throw (new Cancel)->rollBackDatabaseTransaction();}
        throw new Halt;
    }
    /** The product editor says why a domain price did not save; other writers keep the exception. */
    public static function notifyCataloguePrice(string $message): void
    {
        if(self::missing()!==null||!class_exists(EditProduct::class)||!Livewire::current() instanceof EditProduct){return;}
        Notification::make()->danger()->title('Price change refused')->body($message)->send();
        throw (new Halt)->rollBackDatabaseTransaction();
    }
    public static function missing(): ?string
    {
        foreach([\Livewire\LivewireManager::class=>'current',EditService::class=>'getMountedAction',EditInvoice::class=>'getRecord',
            TransactionsRelationManager::class=>'getOwnerRecord',Notification::class=>'make'] as $class=>$method){if(!class_exists($class)||!method_exists($class,$method)){return $class.'::'.$method;}}
        foreach([Halt::class,Cancel::class] as $class){if(!class_exists($class)){return $class;}}
        return null;
    }
}
