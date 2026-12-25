<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue\Publication;
use Paymenter\Extensions\Servers\Domains\Catalogue\OfferState;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\CurrentCost;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Tld};
/** Selection needs a real bound offer and an acquisition/annual-renewal price path.
 * Freshness, terms, account readiness and retail remain independent evaluator checks. No provider I/O. */
final class SellerAvailability
{
    public const READY='ready';
    public const MISSING='missing';
    /** A saved 1-year cost that can't be read, even beside readable ones. A price sync replaces it. */
    public const UNREADABLE='unreadable';
    /** $prices, when the caller already read them, are this offer's own rows from OfferState::prices(). */
    public static function state(Account $account,?Tld $t,?Collection $prices=null): string
    {
        if(!$t||$t->account_fingerprint!==$account->account_fingerprint||$t->registrar_key!==$account->registrar_key){return self::MISSING;}
        $costs=[];$unreadable=false;
        $prices??=OfferState::prices()->where('server_id',$account->server_id)->where('tld',$t->tld)->get();
        foreach($prices as $price){
            if($price->registrar_key!==$account->registrar_key||$price->account_fingerprint!==$account->account_fingerprint||(int)$price->term!==1||$price->currency!=='USD'){continue;}
            if($price->cost_enabled===null){continue;}
            try{$cost=CurrentCost::read($price);}
            catch(\Throwable){$unreadable=true;continue;}
            if($cost->enabled){$costs[$cost->action]=true;}
        }
        // Name the damaged cost before the seller is chosen, so staff sync prices first instead of selling an offer it closes.
        if($unreadable){return self::UNREADABLE;}
        return isset($costs['renew'])&&(isset($costs['register'])||isset($costs['transfer']))?self::READY:self::MISSING;
    }
}
