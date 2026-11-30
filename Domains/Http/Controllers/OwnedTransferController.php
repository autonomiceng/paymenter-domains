<?php
// Enom 444f31c DomainController::transfer; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Http\Controllers;
use Illuminate\Http\Request;
use Paymenter\Extensions\Servers\Domains\Services\Storefront;
use Paymenter\Extensions\Servers\Domains\Http\FormKeys;
/** Public entry only. Checks and native cart admission retain the storefront's independent proof. */
final readonly class OwnedTransferController
{
    public function __construct(private Storefront $storefront) {}
    public function show(Request $request)
    {
        $endings=array_values(array_filter($this->storefront->endings(),fn($row)=>$row['transfer']!==null));
        $names=array_column($endings,'tld'); $raw=$request->query('name');
        $raw=is_string($raw)?substr($raw,0,300):''; $parsed=$raw===''?['sld'=>null,'ending'=>null,'error'=>null]:StorefrontController::parseName($raw,$names);
        $chosen=$request->query('tld'); $chosen=is_string($chosen)?strtolower(trim($chosen)):$chosen; $preferred=in_array($chosen,$names,true)?$chosen:StorefrontController::defaultEnding($names);
        $error=$request->query->has('name') && trim($raw)==='' ? 'Enter a domain name.' : $parsed['error'];
        if ($parsed['ending']!==null) {
            if (in_array($parsed['ending'],$names,true)) { $preferred=$parsed['ending']; }
            else { $error=self::endingRefused($parsed['ending']); }
        } elseif (is_string($chosen) && $chosen!=='' && !in_array($chosen,$names,true) && $error===null) {
            // A link that names an ending we do not transfer gets that answer, never a check of a different name.
            $error=self::endingRefused(preg_match('/^[a-z0-9-]{1,63}(\.[a-z0-9-]{1,63})?$/D',$chosen)?$chosen:null);
        }
        $sld=$parsed['sld']; $results=$sld!==null&&$error===null&&$preferred!==null
            ? [['domain'=>$sld.'.'.$preferred,'sld'=>$sld,'tld'=>$preferred,'status'=>'idle','testEnvironment'=>collect($endings)->firstWhere('tld',$preferred)['testEnvironment']]] : [];
        return view('domains::transfer',compact('endings','preferred','sld','error','results')+['name'=>$raw,
            'testEnvironment'=>$this->storefront->testEnvironment($endings),'checkKey'=>FormKeys::issue($request,'search')]);
    }
    private static function endingRefused(?string $ending): string
    {
        return ($ending===null?'We don’t offer transfers for this ending.':'We don’t offer transfers for .'.$ending.' domains.').' Contact support for help transferring this domain.';
    }
}
