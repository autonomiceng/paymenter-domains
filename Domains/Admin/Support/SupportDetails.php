<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support;
use Filament\Actions\Action;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\{Operations\Authority\AcquisitionAttempt, Operations\Authority\PurchaseFinalAnswer, Operations\Authority\OperationAttempts, Operations\Authority\StepKey, Presentation\StaffTime};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{Labels, RequestReads};
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarAnswers;
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferRejections;
/** The facts registrar support needs to find one request, as plain text for a support ticket. It reads only; nothing is sent. */
final class SupportDetails
{
    public const LABEL='Copy details for support';
    public static function questions(Operation $op): array
    {
        $facts = PurchaseFinalAnswer::attempt($op);
        $results = RegistrarAnswers::results($op, $facts, RegistrarAnswers::correction($op, $facts));
        $questions = [];
        foreach ($results as $result => $fields) {
            $review = isset($fields['all_orders_reviewed']) ? $fields['all_orders_reviewed'].' and ' : '';
            $reference = ($fields['order_reference'] ?? '').(isset($fields['match']) ? ' '.$fields['match'] : '');
            $questions[$result] = match ($result) {
                'accepted' => 'Please confirm '.$fields['confirmed'].(isset($fields['match']) ? ' under ' : (isset($results['not_processed']) ? '. If so, give the ' : ' and give the '))
                    .$reference.(isset($fields['processed_at']) ? ' and '.$fields['processed_at'] : '').'.',
                'not_processed' => (isset($results['accepted']) ? 'If not, confirm' : 'Please confirm').' that '.$review.$fields['confirmed'].'.',
                'transfer_rejected' => (isset($fields['match']) ? 'Please confirm ' : 'Please give the ').$reference.(isset($fields['transfer_status']) ? ' and '.$fields['transfer_status'] : '')
                    .'. Confirm '.$review.$fields[TransferRejections::FINAL].'. State the '.$fields['charge'].' and '.$fields['registrar_refund'].' in USD, including zero for either.',
            }.(isset($fields['case_reference']) ? ' Include the '.$fields['case_reference'].' and '.$fields['evidence'].'.' : '');
        }
        return $questions;
    }
    public static function text(Operation $op): string
    {
        $account=RequestReads::account($op);
        $at=self::requestTime($op);
        return implode("\n",[implode(' ',self::questions($op)),'',
            'Account: '.($account['value']??'Not found').($account['sub']!==null&&$account['value']!==null?' ('.$account['sub'].')':''),
            'Domain: '.($op->domain?->domain??'Not found'),
            'Action: '.Labels::action($op->action),
            'Request time (UTC): '.($at===null?'Not recorded':StaffTime::utc($at)),
            'Our reference: Request #'.$op->id]);
    }
    /** When the request went to the registrar, in UTC, or null when it was not recorded or cannot be read.
     * A renewal's send time is its sealed attempt row; other actions keep it in the retained record. */
    public static function requestTime(Operation $op): ?\DateTimeImmutable
    {
        try {
            $at=match (true) {
                $op->action==='renew' => OperationAttempts::sealed((int)$op->id,StepKey::renew())?->sealedAt,
                AcquisitionAttempt::key($op->action)!==null => RegistrarAnswers::readable($op) ? $op->acquisitionAttempt()?->sentAt() : null,
                default => $op->managementAttempt()?->sealedAt(),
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
