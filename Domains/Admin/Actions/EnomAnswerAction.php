<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Actions;
use Filament\Actions\Action;
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferRejections;
use Filament\Forms\Components\{Checkbox,Hidden,Select,Textarea,TextInput};
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Illuminate\Support\Facades\Auth;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\PurchaseFinalAnswer;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarAnswers as Answers;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\SavedCheck;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\PaidUncertainty;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Support\UnexpectedError;
final class EnomAnswerAction
{
    public static function label(Operation $op): string
    { return 'Resolve with '.PaidUncertainty::registrar($op).' support'; }
    public static function button(Operation $op): string
    { return $op->action !== 'transfer' ? 'Record answer' : (Answers::unprovedTransfer($op, PurchaseFinalAnswer::attempt($op)) ? 'Record order number' : self::label($op)); }
    /** The page passes its settings review stamp and the renewal attempt it already read. */
    public static function make(Operation $op,string $stamp,?RenewalAttempt $renewal=null,?string $identity=null): Action
    {
        $server=(int)$op->server_id;$id=$op->id;$registrar=PaidUncertainty::registrar($op);$transfer=$op->action==='transfer';
        $unproven=Answers::stoppedOrder($op);
        $facts = PurchaseFinalAnswer::attempt($op);
        $results = Answers::results($op, $facts, Answers::correction($op, $facts), $renewal);
        // Staff read a finished transfer's order number in the registrar's own order list, not from support.
        $listed = $transfer && isset($results['accepted']);
        $needs = fn ($key) => fn ($get) => isset($results[$get('outcome')][$key]);
        $negative = $results['transfer_rejected'] ?? $results['not_processed'] ?? [];
        $conflict = isset($negative['all_orders_reviewed']);
        $order = $facts?->purchaseEvidence->order;
        $charge = isset($order['charged_usd']) ? 'The status check recorded USD '.$order['charged_usd'].'. ' : '';
        $totals = $facts?->purchaseEvidence->creditTotals() ?? [];
        $refund = $totals === [] ? '' : 'Status checks recorded USD '.implode(' and USD ', $totals).'. ';
        $options = array_intersect_key(['accepted'=>$listed ? 'Completed: I found the order number' : 'Processed: support confirmed the order number',
            'not_processed'=>$unproven ? 'Not processed: return payment as account credit only' : 'Not processed',
            'transfer_rejected'=>'Rejected: the transfer will not complete'], $results);
        $outcomes = static fn()=>Answers::canRecordNegativeAnswer(\App\Models\User::with('role')->find(Auth::id()))
            ? $options : array_intersect_key($options, ['accepted'=>true]);
        return Action::make('enom_answer')->label(self::button($op))->modalHeading($listed ? self::button($op) : self::label($op))->color('gray')
            // Wait for scheduled checks unless the last one could not reach the registrar.
            ->visible(fn()=>Staff::can(Staff::POLICY)&&Staff::can(Review::permission('enom_answer'))&&Answers::ready($op,app(Clock::class)->now())
                &&(!\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarCheck::scheduled($op)||SavedCheck::outcome($op)==='unavailable')&&($identity??Answers::reviewIdentity($op))!==''&&$outcomes()!==[])
            ->modalDescription($listed ? 'Saving checks the order at '.$registrar.'. It buys nothing.' : 'Saving sends nothing to '.$registrar.'.')
            ->modalSubmitActionLabel($listed ? self::button($op) : 'Record answer')->schema([
                Hidden::make('review_key')->default(fn()=>Review::ticket((int)Auth::id(),$server,null,'enom_answer',$stamp)),
                Hidden::make('operation_id')->default($id)->required(),
                Hidden::make('attempt_hash')->default(fn()=>$identity ?? Answers::reviewIdentity($op))->required(),
                Section::make($listed ? '1. The order in '.$registrar : '1. What '.$registrar.' support said')->contained(false)->schema([
                    Select::make('outcome')->label('Result')->required()->live()->options($outcomes),
                    TextInput::make('order_reference')->label($transfer && !$listed && TransferRejections::numbered($op->registrar_key)?$registrar.' transfer number':'Order number')
                        ->default($results['accepted']['match'] ?? $negative['match'] ?? null)
                        ->helperText($listed ? 'The transfer order for '.$op->domain->domain.' in the '.$registrar.' order list, not the transfer number.' : null)
                        ->required()->visible($needs('order_reference'))->maxLength(20),
                    TextInput::make('processed_at')->label('Processing time')->required()
                        ->visible($needs('processed_at'))
                        ->helperText('As support gave it, with the UTC offset, for example 2026-10-18T05:00:01-07:00.')->maxLength(35),
                    TextInput::make('transfer_status')->label('Exact final transfer status')->required()->maxLength(128)->visible($needs('transfer_status')),
                    ...array_map(fn($key)=>TextInput::make($key)->label($key==='charge'?'Charge (USD)':'Refund (USD)')
                        ->required()->visible($needs($key))
                        ->helperText($key==='charge'?$charge.'Final charge, 0 if none.':$refund.'Registrar refund, 0 if none. The customer gets a full refund. We cover one failed fee.'),
                        array_keys(TransferRejections::AMOUNTS)),
                ]),
                Section::make($listed ? '2. How you know' : '2. The support ticket')->contained(false)->schema([
                    TextInput::make('case_reference')->label('Case number')->maxLength(128)->hidden($listed)->required($needs('case_reference')),
                    Textarea::make('evidence')->label($listed ? 'What you saw' : 'Their answer')->required()->maxLength(2000)
                        ->helperText(fn ($get) => (($detail = $results[$get('outcome')]['evidence'] ?? '') ? 'Include '.$detail.'. ' : '').'Leave out passwords and keys.'),
                    Checkbox::make($conflict ? 'all_orders_reviewed' : 'confirmed')->label(fn($get)=>$listed ? 'This is the one order '.$registrar.' charged for this transfer.' : $registrar.' support '
                        .(isset($results[$get('outcome')]['all_orders_reviewed']) ? 'checked all matching orders, explained the conflict and ' : '')
                        .match(true) {
                            $transfer => 'confirmed '.$negative[TransferRejections::FINAL].'. They confirmed the '.implode(' and ', TransferRejections::AMOUNTS).' in USD, including zero amounts.',
                            $get('outcome')==='not_processed' => 'confirmed '.$negative['confirmed'].'.',
                            default => 'confirmed this result is final.',
                        })->accepted()->required(),
                ]),
            ])->action(function(array $data)use($op,$server,$registrar,$negative,$conflict):void{
                try{
                    if ($conflict) { $data['confirmed'] = ($data['all_orders_reviewed'] ?? false) === true; }
                    if(isset($negative[TransferRejections::FINAL])){$data[TransferRejections::FINAL]=($data['confirmed']??false)===true;}
                    $r=new Review((int)Auth::id(),$server,null,'enom_answer',(string)($data['review_key']??''),'Recorded '.$registrar.' support answer');
                    app(StaffSettingsWrites::class)->run($r,$data);
                    Notification::make()->success()->title($registrar.' answer recorded')->send();
                }catch(\Throwable $e){
                    Notification::make()->danger()->title('Could not finish recording the answer')->body(UnexpectedError::explain($e,'registrar answer',$op->id,failed:'Reload the page to see if it saved.'))->send();
                }
            });
    }
}
