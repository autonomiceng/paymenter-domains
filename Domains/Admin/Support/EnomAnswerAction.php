<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support;
use Filament\Actions\Action;
use Filament\Forms\Components\{Checkbox,Hidden,Select,Textarea,TextInput};
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Illuminate\Support\Facades\Auth;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\PurchaseFinalAnswer;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt;
use Paymenter\Extensions\Servers\Domains\Services\RegistrarAnswers as Answers;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
final class EnomAnswerAction
{
    public static function label(Operation $op): string
    { return 'Resolve with '.self::registrar($op).' support'; }
    private static function registrar(Operation $op): string
    { return Accounts::displayName($op->registrar_key) ?? 'Enom'; }
    /** The button names what it does; its dialog keeps the support heading. A transfer's rejection keeps its own label. */
    public static function button(Operation $op): string {return $op->action==='transfer'?self::label($op):'Record answer';}
    /** Unreadable saved attempt data never offers Not processed, nor does a renewal a check already saw charged or extended. */
    private static function accepted(Operation $op,?RenewalAttempt $renewal): bool
    {return !Answers::readable($op)||Answers::capturedReference($op)!==null||Answers::acquisitionProof($op)
        ||($op->action==='renew'?($renewal??RenewalAttempt::of($op))->acceptance()!==null:isset($op->acquisitionAttempt()?->decision()['evidence']['registration']))&&!Answers::stoppedOrder($op)
        ||$op->action==='renew'&&Answers::renewalProof($op,$op->domain()->firstOrFail());}
    /** One request's answer. The stamp is the settings review the page opened on. Step 1 is what support said, step 2 the ticket.
     * $renewal: the renewal's attempt facts the page already read. */
    public static function make(Operation $op,string $stamp,?RenewalAttempt $renewal=null,?string $identity=null): Action
    {
        $server=(int)$op->server_id;$id=$op->id;$registrar=self::registrar($op);$transfer=$op->action==='transfer';
        $unproven=Answers::stoppedOrder($op);
        $correction = Answers::correction($op);
        $facts = PurchaseFinalAnswer::attempt($op);
        $order = $facts?->purchaseEvidence->order;
        $conflict = $facts?->purchaseEvidence->conflict ?? false;
        $mixed = $facts && PurchaseFinalAnswer::needsExplanation($op, $facts, $correction);
        $charge = isset($order['charged_usd']) ? 'The status check recorded USD '.$order['charged_usd'].'. ' : '';
        $totals = $facts?->purchaseEvidence->creditTotals() ?? [];
        $refund = $totals === [] ? '' : 'Status checks recorded USD '.implode(' and USD ', $totals).'. ';
        $options = $transfer ? ['transfer_rejected'=>'Rejected: the transfer will not complete']
            : ($correction ? ['not_processed'=>'Not processed: no order and no charge'] : (self::accepted($op,$renewal)
                ? ['accepted'=>'Processed: support confirmed the order number']
                : ['accepted'=>'Processed: '.$registrar.' made the order','not_processed'=>'Not processed: no order and no charge']));
        $outcomes = static fn()=>isset($options['not_processed'])&&!Answers::canRecordNotProcessed(\App\Models\User::with('role')->find(Auth::id()))
            ? array_diff_key($options,['not_processed'=>true]) : $options;
        return Action::make('enom_answer')->label(self::button($op))->modalHeading(self::label($op))->color('gray')
            // While an automatic check is scheduled the system can still read the result itself, so staff wait for it before asking
            // support, unless the last check could not reach the registrar.
            ->visible(fn()=>Staff::can(Staff::POLICY)&&Staff::can(Review::permission('enom_answer'))&&Answers::ready($op,app(Clock::class)->now())
                &&(!\Paymenter\Extensions\Servers\Domains\Services\RegistrarCheck::scheduled($op)||($op->policy['status_check']['outcome']??null)==='unavailable')&&($identity??Answers::reviewIdentity($op))!==''&&$outcomes()!==[])
            ->modalDescription('Record what '.$registrar.' support found for Request #'.$id.'. Saving sends nothing to '.$registrar.'.')
            ->modalSubmitActionLabel('Record answer')->schema([
                Hidden::make('review_key')->default(fn()=>Review::ticket((int)Auth::id(),$server,null,'enom_answer',$stamp)),
                Hidden::make('operation_id')->default($id)->required(),
                Hidden::make('attempt_hash')->default(fn()=>$identity ?? Answers::reviewIdentity($op))->required(),
                Section::make('1. What '.$registrar.' support said')->contained(false)->schema([
                    Select::make('outcome')->label('Result')->required()->live()->options($outcomes),
                    TextInput::make('order_reference')->default(fn()=>$transfer?($op->acquisitionAttempt()?->reply()['evidence']['evidence']['transferReference']??null):(Answers::capturedReference($op)??($unproven?$op->provider_order_id:null)))->label(fn($get)=>$get('outcome')==='transfer_rejected'&&$op->registrar_key==='enom'?'Enom transfer number':'Order number')
                        ->helperText(fn($get)=>$get('outcome')==='not_processed'?'Leave blank when there was no order.':'As support gave it. Saving it sends no new order.')->maxLength(20)
                        // The saved order number is not sent with a Not processed answer; the answer keeps it from the request.
                        ->visible(fn($get)=>!($get('outcome')==='not_processed'&&$unproven)),
                    TextInput::make('processed_at')->label('Processing time')->required()
                        ->visible(fn($get)=>$get('outcome')==='accepted'&&$op->registrar_key==='namesilo')
                        ->helperText('As support gave it, with the UTC offset, for example 2026-10-18T05:00:01-07:00.')->maxLength(35),
                    TextInput::make('transfer_status')->label('Final transfer status')->required()->maxLength(128)
                        ->visible(fn($get)=>$get('outcome')==='transfer_rejected'&&$op->registrar_key==='namesilo')
                        ->helperText('As support gave it.'),
                    TextInput::make('charge')->label('Charge (USD)')->required()->visible(fn($get)=>$get('outcome')==='transfer_rejected')
                        ->helperText($charge.'The final charge for this transfer, including zero.'),
                    TextInput::make('registrar_refund')->label('Refund (USD)')->required()->visible(fn($get)=>$get('outcome')==='transfer_rejected')
                        ->helperText($refund.'The settled refund, including zero. The customer gets their full payment back. We cover one failed fee.'),
                ]),
                Section::make('2. The support ticket')->contained(false)->schema([
                    TextInput::make('case_reference')->label('Case number')->maxLength(128)
                        ->required(fn ($get) => $mixed && $get('outcome') !== 'accepted')
                        ->helperText(fn ($get) => $mixed && $get('outcome') !== 'accepted' ? null : 'Optional.'),
                    Textarea::make('evidence')->label('Their answer')->required()->maxLength(2000)
                        ->helperText(fn ($get) => $mixed && $get('outcome') !== 'accepted'
                            ? 'Include how support reconciled the earlier checks and confirmed the final result.'
                                .($order ? ' Include order '.$order['reference'].' in the reply.' : '').' Leave out passwords and keys.'
                            : 'Paste the reply from support. Leave out passwords and keys.'),
                    // One confirmation. On a transfer it also states the result and amounts are final, which the writer requires.
                    Checkbox::make($conflict ? 'all_orders_reviewed' : 'confirmed')->label(fn($get)=>$conflict && $get('outcome') !== 'accepted'
                        ? $registrar.' support checked every order that could match this request and explained the conflicting records. The result and any amounts above are final.'
                        : ($transfer?$registrar.' support confirmed this account and request, that the transfer cannot complete later, and that the charge and refund are final'
                            :($op->action === 'register' && $get('outcome') === 'not_processed'
                                ? $registrar.' support confirmed there was no order or charge and this request cannot complete later'
                                : $registrar.' support checked this account and request, including whether an order or charge was made')))->accepted()->required(),
                ]),
            ])->action(function(array $data)use($server,$registrar,$transfer,$conflict):void{
                try{
                    if ($conflict) { $data['confirmed'] = ($data['all_orders_reviewed'] ?? false) === true; }
                    if($transfer){$data['final_confirmed']=($data['confirmed']??false)===true;}
                    $r=new Review((int)Auth::id(),$server,null,'enom_answer',(string)($data['review_key']??''),'Recorded '.$registrar.' support answer');
                    app(StaffSettingsWrites::class)->run($r,$data);
                    Notification::make()->success()->title($registrar.' answer recorded')->body('Processed orders are checked again. Failed orders use the existing payment return.')->send();
                }catch(\Throwable $e){
                    Notification::make()->danger()->title('Could not finish recording the answer')->body($e instanceof \DomainException?$e->getMessage():'Reload the page. If the answer was saved, payment recovery will continue automatically.')->send();
                }
            });
    }
}
