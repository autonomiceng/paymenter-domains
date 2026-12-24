<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Access;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{StaffOperationReview, StaffReviewRefused};
/** Server-only render facts. Capture afresh for each table build; never retain on a component. */
final readonly class StaffGrants
{
    private function __construct(public bool $costs, public bool $metadata, public bool $policy, public bool $approveCosts, public bool $reviewPayment, public bool $orders, public bool $manage, private User $viewer) {}
    /** Whether the write would let this viewer release the request. */
    public function releases(Operation $op): bool
    { try { StaffOperationReview::requirePermission($this->viewer, 'release', $op); return true; } catch (StaffReviewRefused) { return false; } }
    private static function viewer(): ?User
    {return ($user=Auth::user()) instanceof User ? Staff::viewer($user) : null;}
    /** Require each right. A list gives alternatives for one requirement, such as the two ways to save prices. */
    public static function step(string $action,string|array ...$rights): string
    {
        $viewer=self::viewer();
        foreach($rights as $right){
            if(!$viewer||!array_filter((array)$right,$viewer->hasPermission(...))){return 'Ask staff who can '.lcfirst($action);}
        }
        return $action;
    }
    public static function current(): self
    {
        $current=self::viewer();
        abort_unless($current!==null && $current->hasPermission(Staff::VIEW),403);
        return new self($current->hasPermission(Staff::COSTS),$current->hasPermission(Staff::METADATA),$policy=$current->hasPermission(Staff::POLICY),
            StaffFinancialRights::approvesCosts($current),\Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionPaymentReviews::allowed($current),
            $policy&&$current->hasPermission('admin.domains.settings.processing'),$current->hasPermission('admin.domains.manage'),$current);
    }
}
