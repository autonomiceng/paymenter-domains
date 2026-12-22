<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use Paymenter\Extensions\Servers\Domains\Catalogue\{Cost, Retail};
use Paymenter\Extensions\Servers\Domains\Data\CostUnit;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{CardFee, PricingRule, RetailLine};

$rule = PricingRule::DEFAULT;
$at = new DateTimeImmutable('2026-01-01T00:00:00+00:00');
$cost = static fn (string $amount, string $action = 'register', int $term = 1, string $source = 'enom_bulk_bucket_1', CostUnit $unit = CostUnit::Annual)
    => new Cost($action, $term, true, $amount, $unit, $source, $at, $at->modify('+1 day'));
$price = static fn (string $amount, array $rule, string $action = 'register', int $term = 1) => Retail::quote($cost($amount, $action, $term), $rule);
same('13.00', $price('10.0000', $rule, 'register'), 'Default percent');
foreach (['none' => '10.01', 'whole' => '11.00', 'half' => '10.50', 'ending_99' => '10.99'] as $round => $expected) {
    same($expected, $price('10.0050', [...$rule, 'markup' => '0', 'round_up' => $round], 'register'), 'Rounding '.$round);
}
same('10.99', $price('10.9900', [...$rule, 'markup' => '0', 'round_up' => 'ending_99'], 'register'), 'Exact .99 unchanged');
same('11.99', $price('10.9901', [...$rule, 'markup' => '0', 'round_up' => 'ending_99'], 'register'), 'Above .99 rounds up');
same('12.50', $price('10.0000', [...$rule, 'mode' => 'markup_amount', 'markup' => '2.50'], 'renew'), 'Fixed markup');
same('3.00', $price('1.0049', [...$rule, 'markup' => '0'], 'renew', 3), 'Retail rounds per year before multiplication');
same('1.00', $price('0.9960', [...$rule, 'markup' => '0'], 'register'), 'Per-year cent rounding');
$reject = static function (callable $call): void {
    try { $call(); expect(false, 'Invalid pricing escaped'); } catch (InvalidArgumentException|RuntimeException $e) {
        if ($e->getMessage() === 'Invalid pricing escaped') { throw $e; }
    }
};
foreach (['-1', '1e2', 'NaN', '1.00001', ' 1', '100000000.0000'] as $invalid) {
    $reject(static fn () => $price($invalid, $rule, 'renew'));
}
$reject(static fn () => $price('99999999.9999', [...$rule, 'markup' => '100000.00'], 'register'));
$reject(static fn () => PricingRule::total('9999999999.99', 10));
$reject(static fn () => PricingRule::minor(1.001));
$reject(static fn () => PricingRule::total('1.00', 0));
$reject(static fn () => PricingRule::validate([...$rule, 'mode' => 'fixed', 'fixed' => ['register' => '0.00']]));
same(-123, PricingRule::minor('-1.23'), 'Signed native adjustment');
same(123, PricingRule::minor(1.23), 'Exact native float compatibility');
same(null, PricingRule::wholesale('broken'), 'Malformed wholesale unknown');
$fixed = [...$rule, 'mode' => 'fixed', 'fixed' => ['register' => '5.00', 'renew' => '6.00', 'transfer' => '7.00']];
same('6.00', $price('10.0000', $fixed, 'renew'), 'Fixed action price');
// Longer registrations: a bracket rate prices every year; other sources add renewal years to the first year.
same('16.00', Retail::quote($cost('8.0000', 'register', 2, 'enom_bulk_bucket_2'), [...$rule, 'markup' => '0'],
    ['register:1' => $cost('10.0000'), 'renew:1' => $cost('12.0000', 'renew')]), 'Bracket rate prices every year');
$annual = ['register:1' => $cost('10.0050', 'register', 1, 'namesilo_account_annual'), 'renew:1' => $cost('12.0050', 'renew', 1, 'namesilo_account_annual')];
$three = $cost('30.0000', 'register', 3, 'namesilo_account_term', CostUnit::TermTotal);
same('34.03', Retail::quote($three, [...$rule, 'markup' => '0'], $annual), 'First year plus two rounded renewal years');
same('17.00', Retail::quote($three, $fixed, $annual), 'Fixed first year plus two fixed renewal years');
same(null, Retail::quote($three, $rule, ['register:1' => $annual['register:1']]), 'A missing renewal cost leaves the term unpriced');
same('6.00', Retail::quote($cost('3.0001', 'renew', 3, 'namesilo_account_term', CostUnit::TermTotal), [...$rule, 'markup' => '0', 'round_up' => 'whole']),
    'A term total rounds from its exact annual share');
$ceiling = [...$fixed, 'fixed' => array_fill_keys(['register', 'renew', 'transfer'], '9999999999.99')];
$reject(static fn () => $price('10.0000', $ceiling, 'renew', 2));
$reject(static fn () => Retail::quote($three, $ceiling, $annual));
same(true, RetailLine::positiveNet('12.00', '2.00', '1.00'), 'Positive discounted line may be below cost');
same(false, RetailLine::positiveNet('12.00', '2.00', '10.00'), 'Zero net line refused separately from margin');
// Fee-inclusive markup covers the fee on the final rounded price.
$feeRule = [...$rule, 'mode' => 'markup_fee_percent', 'markup' => '5.00', 'round_up' => 'ending_99',
    'card_fee' => ['percent' => '2.90', 'fixed' => '0.30']];
foreach (['2' => '2.99', '14' => '15.99', '40' => '43.99', '80' => '86.99'] as $wholesale => $expected) {
    same($expected, $price((string)$wholesale, $feeRule, 'register'), 'Fee-inclusive table '.$wholesale);
}
same('260.97', $price('80', $feeRule, 'register', 3), 'Fee retail rounds before multiplying years');
same('1.00', $price('1', [...$feeRule, 'markup'=>'0', 'round_up'=>'none', 'card_fee'=>['percent'=>'0','fixed'=>'0']], 'renew'), 'Exact fee boundary');
same('1.01', $price('1.0001', [...$feeRule, 'markup'=>'0', 'round_up'=>'none', 'card_fee'=>['percent'=>'0','fixed'=>'0']], 'renew'), 'Fee mode never rounds below required price');
same('0.99', $price('0.9900', [...$feeRule, 'markup'=>'0', 'card_fee'=>['percent'=>'0','fixed'=>'0']], 'renew'), 'Exact .99 fee boundary');
same('1.99', $price('0.9901', [...$feeRule, 'markup'=>'0', 'card_fee'=>['percent'=>'0','fixed'=>'0']], 'renew'), 'Above .99 fee boundary');
$reject(static fn()=>$price('1', [...$feeRule, 'markup'=>'5', 'card_fee'=>['percent'=>'99','fixed'=>'0']], 'renew'));
$reject(static fn()=>$price('99999999.9999', [...$feeRule, 'markup'=>'100000', 'card_fee'=>['percent'=>'0','fixed'=>'0']], 'renew'));
$reject(static fn()=>PricingRule::validate([...$feeRule, 'card_fee'=>['percent'=>'100','fixed'=>'0']]));
foreach (['validate', 'describe', 'price'] as $method) {
    $missingFee=$feeRule;unset($missingFee['card_fee']);
    $reject(static fn()=>$method==='price'?$price('6',$missingFee,'register'):PricingRule::$method($missingFee));
}
$reject(static fn()=>PricingRule::validate([...$feeRule,'card_fee'=>'invalid']));
same('0.6032', \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\CardFee::profit('2.99','2.0000',$feeRule['card_fee']), 'Rough profit includes fee on final price');
same(true, \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\CardFee::losesMoney('2.00','2.0000',$feeRule['card_fee']), 'Separate fee loss above registrar cost');
same('100000000.00', $price('99999999.9999', [...$feeRule,'markup'=>'0','round_up'=>'none','card_fee'=>['percent'=>'0','fixed'=>'0']], 'register'), 'Large supported cost rounds safely');
same('2.9% + $0.30',CardFee::describe(['percent'=>'2.9','fixed'=>'0.3']),'Shared fee description validates and canonicalizes input');
same('0% + $0.00',CardFee::describe(['percent'=>'0','fixed'=>'0']),'Zero fee description');
same('10% + $1.00',CardFee::describe(['percent'=>'10','fixed'=>'1']),'Whole percent description keeps significant zero');
$reject(static fn()=>CardFee::describe(['percent'=>'100','fixed'=>'0']));
// Numeric scalar inputs retain their existing canonicalization; malformed members fail before casting.
foreach([0,1,1.25,'2.50',true] as $value){
    same(CardFee::validate(['percent'=>(string)$value,'fixed'=>(string)$value]),CardFee::validate(['percent'=>$value,'fixed'=>$value]),'Scalar fee amounts keep their accepted behavior');
    same(PricingRule::validate([...$rule,'markup'=>(string)$value]),PricingRule::validate([...$rule,'markup'=>$value]),'Scalar markup keeps its accepted behavior');
    if($value!==0){
        $values=array_fill_keys(['register','renew','transfer'],$value);
        same(PricingRule::validate([...$fixed,'fixed'=>array_map('strval',$values)]),PricingRule::validate([...$fixed,'fixed'=>$values]),'Scalar fixed prices keep their accepted behavior');
    }
}
$invalidAmount=static function(Closure $call):void{
    try{$call();expect(false,'Malformed monetary member escaped');}
    catch(InvalidArgumentException $error){same('Enter a valid nonnegative amount.',$error->getMessage(),'Malformed monetary member uses the existing validation exception');}
};
foreach([[],['nested'=>'1'],new stdClass] as $value){
    foreach(['percent','fixed'] as $key){$invalidAmount(static fn()=>CardFee::validate([...CardFee::DEFAULT,$key=>$value]));}
    $invalidAmount(static fn()=>PricingRule::validate([...$rule,'markup'=>$value]));
    if(!is_array($value)){$invalidAmount(static fn()=>PricingRule::validate([...$fixed,'fixed'=>$value]));}
    foreach(['register','renew','transfer'] as $action){$invalidAmount(static fn()=>PricingRule::validate([...$fixed,'fixed'=>[...$fixed['fixed'],$action=>$value]]));}
}
echo "Exact pricing and margin checks passed.\n";
