<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Quoted registration terms and the price list renewal explanation.
require __DIR__.'/native-app.php';
require __DIR__.'/Support/storefront.php';
require dirname(__DIR__).'/Domains/routes/web.php';
storefrontViews();
$why = 'Registrars price registration and renewal separately.';
$data = storefrontData();
$text = static fn (string $html): string => trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES)));
$data['results'][0]['facts'] = storefrontTermFacts([1 => '12.00', 3 => '40.00']);
$data['results'][0]['term'] = 3;
$row = storefrontDom(view('domains::search', $data)->render());
same('$40.00', $row->evaluate('string(//*[@data-register-total][1])'), 'The quoted total uses the published multi-year offer');
same('$12.00 first year, then $14.00 each', str_replace("\u{00A0}", ' ', $row->evaluate('string(//*[@data-register-split][1])')), 'The total breaks out the first year and later years');
same('Renews at $14.00 every year from year 4.', $row->evaluate('string(//*[@data-register-renewal][1])'), 'Renewal starts after the bought term');
// Price list: one sentence under the table.
$rows = storefrontData()['endings'];
$list = $text(view('domains::pricing', ['rows' => $rows, 'guest' => true, 'testEnvironment' => false])->render());
expect(str_contains($list, $why), 'The price list says why Register and Renew differ');
$same = array_map(static fn ($row) => [...$row, 'renew' => $row['register']], $rows);
expect(!str_contains($text(view('domains::pricing', ['rows' => $same, 'guest' => true, 'testEnvironment' => false])->render()), $why), 'Equal prices need no sentence');
$nativeSuccessful = true; echo "First-year price note passed.\n";
