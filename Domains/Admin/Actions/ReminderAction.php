<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Actions;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReason;
use Filament\Actions\Action;
use Filament\Forms\Components\{Hidden,TextInput,Textarea};
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Paymenter\Extensions\Servers\Domains\Presentation\Missing;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderSchedules;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Admin\Support\FieldRules;
use Paymenter\Extensions\Servers\Domains\Support\UnexpectedError;
/** Optional reminders never toggle mandatory paid-order or recorded-credit notices. */
final class ReminderAction
{
    /** The Reminder emails switch. The revision is the one this page showed, so a stale page is refused. */
    public static function toggle(int $server): Action
    {
        $row=ReminderSchedules::read($server);
        $before=ReminderSchedules::storedDays($row?->before_days);$after=ReminderSchedules::storedDays($row?->after_days);
        // Reminders email customers, so turning them on or off asks first, as the Orders and Renewals switches do.
        $on=(bool)($row?->enabled??false);
        return Action::make('reminders_switch_'.$server)->visible(fn()=>Staff::can(Staff::POLICY)&&$row!==null&&$before!==null&&$after!==null)->arguments(['revision'=>$row?->revision])
            ->requiresConfirmation()->modalHeading($on?'Turn off reminder emails?':'Turn on reminder emails?')->modalSubmitActionLabel($on?'Turn off':'Turn on')
            ->modalDescription($on?'Customers stop getting renewal reminder emails for this account’s domains until you turn this back on.':'Customers start getting renewal reminder emails'.($before!==null&&$after!==null?' '.self::dayList($before,'before').' and '.self::dayList($after,'after').' expiry':'').'.')
            ->action(function(array $arguments)use($server,$row,$before,$after):void {
                try{ReminderSchedules::save(Auth::user(),$server,(int)$arguments['revision'],!$row->enabled,implode(',',$before),implode(',',$after),$row->enabled?'Turned off':'Turned on');Notification::make()->success()->title('Reminders saved')->send();}
                catch(\Throwable $e){Notification::make()->danger()->title("Couldn't save reminders")->body(UnexpectedError::explain($e,'reminder switch',$server,'Reload the account page, then try again.'))->send();}
            });
    }
    public static function make(int $server): Action
    {
        $row=ReminderSchedules::read($server);
        $before=ReminderSchedules::storedDays($row?->before_days);$after=ReminderSchedules::storedDays($row?->after_days);
        return Action::make('reminders_'.$server)->label('Edit reminders')->color('gray')
            ->visible(fn()=>Staff::can(Staff::POLICY)&&$row!==null)
            ->requiresConfirmation()->modalHeading('Edit reminders?')->modalSubmitActionLabel('Save')
            ->modalDescription('Set the days around expiry when reminders go out.')
            ->schema([Hidden::make('revision')->default($before!==null&&$after!==null?$row?->revision:null),
                TextInput::make('before')->label('Days before expiry')->default($before===null?null:implode(',',$before))->placeholder($before===null?Missing::LABEL:null)->required()->maxLength(80)->rule(self::days())->helperText(self::HELP),
                TextInput::make('after')->label('Days after expiry')->default($after===null?null:implode(',',$after))->placeholder($after===null?Missing::LABEL:null)->required()->maxLength(80)->rule(self::days())->helperText(self::HELP),
                Textarea::make('reason')->label('Reason')->required()->minLength(5)->maxLength(500)->rows(2)->rules(['regex:'.StaffReason::SINGLE_LINE])->validationMessages(['regex'=>'Use one line.'])->helperText('Do not include credentials.')])
            ->action(function(array $data)use($server,$row):void {
                try{if(!isset($data['revision'])){throw new \DomainException('Reviewed reminder revision required.');}ReminderSchedules::save(Auth::user(),$server,(int)$data['revision'],(bool)$row->enabled,(string)$data['before'],(string)$data['after'],trim((string)$data['reason']));Notification::make()->success()->title('Reminders saved')->send();}
                catch(\InvalidArgumentException $e){Notification::make()->danger()->title("Couldn't save reminders")->body($e->getMessage())->send();throw new \Filament\Support\Exceptions\Halt();}
                catch(\Throwable $e){Notification::make()->danger()->title("Couldn't save reminders")->body(UnexpectedError::explain($e,'reminder save',$server,'Reload the account page, then check the reminder days and your permissions before saving again.'))->send();}
            });
    }
    private static function dayList(array $days,string $when): string
    { return $days===[]?'no days '.$when:implode(', ',$days).' '.(count($days)===1&&$days[0]===1?'day':'days').' '.$when; }
    private const HELP='Days from 0 to 365, separated by commas.';
    /** Names the first day the save would refuse, under the field. */
    private static function days(): \Illuminate\Contracts\Validation\ValidationRule
    {
        return FieldRules::rule(static function(mixed $value,\Closure $fail):void {
            foreach(preg_split('/[\s,]+/',trim((string)$value),-1,PREG_SPLIT_NO_EMPTY)?:[] as $part){
                if(!ctype_digit($part)||(int)$part>365){$fail('"'.mb_strimwidth($part,0,20,'...').'" is not a day from 0 to 365.');return;}
            }
            try{ReminderSchedules::offsets((string)$value);}catch(\InvalidArgumentException $e){$fail($e->getMessage());}
        });
    }
}
