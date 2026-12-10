<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\{Row,Value};
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Presentation\{Reader,State};
use Paymenter\Extensions\Servers\Domains\Services\{AccountMoneyHolds,StaffOperationReview};
final class AccountMoneyHoldActions
{
    public const ANCHOR='notice-account-hold';
    public static function notices(Domain $d, ?callable $release=null): array { return self::customerNotices((int)$d->user_id,$release); }
    public static function customerNotices(int $customer, ?callable $release=null): array
    {
        try { $holds=self::open($customer); }
        catch (\Throwable) { return [Row::notice('account-hold',Value::state(State::CouldntRead,Reader::Staff,AccountMoneyHolds::UNAVAILABLE))->target()]; }
        $rows=[];
        foreach($holds as $i=>$hold){
            $key=AccountMoneyHolds::key($hold['dispute']);
            $action=$release?$release('release_money_hold_'.$key):null;
            $value=Value::state(State::NeedsReview,Reader::Staff,AccountMoneyHolds::cause($hold));
            $rows[]=$i>0?Row::make('Account hold',$value)->key('row-account-hold-'.$key)->actions(...array_filter([$action]))
                :Row::notice('account-hold',$value->note('New orders, transfers out and domain payouts wait.'),$action)->target();
        }
        return $rows;
    }
    private static function open(int $customer): array
    { $owner=User::find($customer);return $owner?AccountMoneyHolds::open($owner):[]; }
    public static function customerHeld(int $customer): bool
    { try{return self::open($customer)!==[];}catch(\Throwable){return true;} }
    public static function actions(Domain $d): array { return self::customerActions((int)$d->user_id); }
    public static function customerActions(int $customer): array
    {
        try{StaffOperationReview::requirePermission(Auth::user(),'release',null);$holds=self::open($customer);}catch(\Throwable){return [];}
        return array_map(function($hold)use($customer): Action {
            $key=AccountMoneyHolds::key($hold['dispute']);
            return Action::make('release_money_hold_'.$key)->label('Release hold')->requiresConfirmation()->modalHeading('Release hold')
                ->modalSubmitActionLabel('Release hold')->modalDescription('Releases the account hold. The dispute and any unpaid bill remain.')
                ->action(function()use($customer,$key):void {
                    try{AccountMoneyHolds::release(Auth::user(),$customer,$key);Notification::make()->success()->title('Hold released')->send();}
                    catch(\Throwable){Notification::make()->danger()->title("Couldn't release hold")->body('Reload the page and try again.')->send();}
                });
        },$holds);
    }
}
