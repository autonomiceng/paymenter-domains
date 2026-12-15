<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
/** Server-only render facts. Capture afresh for each table build; never retain on a component. */
final readonly class StaffGrants
{
    private function __construct(public bool $costs, public bool $metadata, public bool $policy, public bool $approveCosts, public bool $reviewPayment, public bool $orders, public bool $manage, public bool $release, public bool $fund) {}
    private static function viewer(): ?User
    {return ($user=Auth::user()) instanceof User ? User::with('role')->find($user->getKey()) : null;}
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
        $manage=$current->hasPermission('admin.domains.manage'); $fund=$current->hasPermission('admin.domains.fund');
        return new self($costs=$current->hasPermission(Staff::COSTS),$current->hasPermission(Staff::METADATA),$policy=$current->hasPermission(Staff::POLICY),
            $costs&&$manage&&$fund,\Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionPaymentReviews::allowed($current),
            $policy&&$current->hasPermission('admin.domains.settings.processing'),$manage,$manage&&$current->hasPermission('admin.domains.operations.release'),$fund);
    }
}
