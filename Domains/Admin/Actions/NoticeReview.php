<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Actions;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\NoticeReviews;
use Paymenter\Extensions\Servers\Domains\Support\UnexpectedError;
/** One review of the current open notice problems; never resend an uncertain notice. */
final class NoticeReview
{
    public static function action(Domain $d): Action
    {
        $reviews=app(NoticeReviews::class);$actor=Auth::user();$ticket=$reviews->offer($actor instanceof \App\Models\User?$actor:null,$d);
        return Action::make('notice_review')->label('Mark reminder checked')->size('sm')->color('gray')
            ->visible($ticket!==null)->arguments(['review_key'=>$ticket])
            ->action(function($livewire)use($d,$reviews):void {
                try{$reviews->review(Auth::user(),(int)$d->id,(string)($livewire->mountedActions[array_key_last($livewire->mountedActions)]['arguments']['review_key']??''),true);
                    Notification::make()->success()->title('Saved')->send();
                }catch(\Throwable $error){Notification::make()->danger()->title("Couldn't save")->body(UnexpectedError::explain($error,'reminder review',(int)$d->id,'Reload this page, then try again.'))->send();}
            });
    }
}
