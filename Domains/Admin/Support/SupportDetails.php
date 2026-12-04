<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support;
use Paymenter\Extensions\Servers\Domains\Presentation\StaffTime;
use Filament\Actions\Action;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionAttempt,OperationAttempts,StepKey};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestReads;
use Paymenter\Extensions\Servers\Domains\Services\RegistrarAnswers;
/** The facts registrar support needs to find one request, as plain text for a support ticket. It reads only; nothing is sent. */
final class SupportDetails
{
    public const LABEL='Copy details for support';
    public static function text(Operation $op): string
    {
        $account=RequestReads::account($op);
        $at=self::requestTime($op);
        $sent=$at===null?null:StaffTime::utc($at, StaffTime::UTC_SECONDS);
        $order=$op->provider_order_id??($op->action==='transfer'?(RegistrarAnswers::readable($op)?$op->acquisitionAttempt()?->reply()['evidence']['evidence']['transferReference']??null:null):RegistrarAnswers::capturedReference($op));
        $ask=$op->action==='transfer'?'Please confirm the final status of this transfer and any charge or refund on our account.'
            :'Please confirm whether this request created an order or charged our account.';
        $lines=[$ask,'',
            'Account: '.($account['value']??'Not found').($account['sub']!==null&&$account['value']!==null?' ('.$account['sub'].')':''),
            'Domain: '.($op->domain?->domain??'Not found'),
            'Action: '.Labels::action($op->action),
            'Request time (UTC): '.($sent??'Not recorded'),
            'Our reference: Request #'.$op->id,
            ...(is_string($order)&&$order!==''?['Order number: '.$order]:[])];
        return implode("\n",$lines);
    }
    /** When the request went to the registrar, in UTC, or null when it was not recorded or cannot be read.
     * A renewal's send time is its sealed attempt row; other actions keep it in the retained record. */
    public static function requestTime(Operation $op): ?\DateTimeImmutable
    {
        try {
            $at=match (true) {
                $op->action==='renew' => OperationAttempts::sealed((int)$op->id,StepKey::renew())?->sealedAt,
                AcquisitionAttempt::key($op->action)!==null => RegistrarAnswers::readable($op) ? $op->acquisitionAttempt()?->sentAt() : null,
                isset($op->attempt['dispatch_attempted_at']) => new \DateTimeImmutable((string)$op->attempt['dispatch_attempted_at']),
                default => null,
            };
            return $at?->setTimezone(new \DateTimeZone('UTC'));
        }
        catch (\Throwable) { return null; }
    }
    /** Copies in the browser. The text rides in a data attribute, so no request data enters the click script.
     * Filament prints extra attributes unescaped, so the text is escaped here and the browser reads it back unchanged. */
    public static function action(Operation $op): Action
    {
        return Sheet::button(Action::make('copy_support_details')->label(self::LABEL)
            ->extraAttributes(['data-copy'=>e(self::text($op))])
            ->alpineClickHandler("(navigator.clipboard?.writeText(\$el.dataset.copy) ?? Promise.reject()).then(() => new FilamentNotification().title('Details copied').success().send()).catch(() => new FilamentNotification().title('Could not copy details').body('Your browser blocked the clipboard.').danger().send())"));
    }
}
