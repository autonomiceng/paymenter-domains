<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Customer;
use App\Models\Service;
use Illuminate\Database\Eloquent\Builder;
use Paymenter\Extensions\Servers\Domains\Models\Account;
/** A customer's hosting for a domain name: their services that carry it and that no registrar account of ours sells. */
final class NameHosting
{
    /** @param string $domain a canonical name; hosting may keep it with a trailing dot */
    public static function services(?int $user,string $domain): Builder
    {
        return Service::where('user_id',$user)->whereHas('product',fn($q)=>$q->whereNull('server_id')->orWhereNotIn('server_id',Account::select('server_id')))
            ->whereHas('properties',fn($q)=>$q->where('key','domain')->whereRaw('lower(trim(value)) in (?, ?)',[$domain,$domain.'.']));
    }
    /** Whether the name has active hosting on a server, so new DNS starts with us (NewDomainDns). An unpaid order has no DNS zone yet and may never get one. */
    public static function active(int $user,string $domain): bool
    { return self::services($user,$domain)->where('status',Service::STATUS_ACTIVE)->whereHas('product',fn($q)=>$q->whereNotNull('server_id'))->exists(); }
}
