<?php
// Preserve the real changed-price snapshot while rendering a supplied native theme for local screenshots.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
expect(is_dir($argv[1]),'Artifact directory must exist');
$theme=($argv[2]??(getenv('DOMAINS_RENDER_THEME_ROOT')?:'')).'/theme';expect(is_file($theme.'/views/cart.blade.php'),'Supply a Paymenter theme directory parent');
$themeRoot=dirname($theme);
$loader->addPsr4('Paymenter\\Extensions\\Others\\BecoAdmin\\',$themeRoot.'/extensions/BecoAdmin/',true);
(new Paymenter\Extensions\Others\BecoAdmin\BecoAdmin)->boot();
app('router')->getRoutes()->refreshNameLookups();
require_once $fixture.'/app/Classes/helpers.php';
app()->instance(\Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartAdmission::class,$admission);
app()->instance(\Paymenter\Extensions\Servers\Domains\Storefront\Storefront::class,$storefront);
app('view')->prependLocation($theme.'/views');
Illuminate\Support\Facades\Blade::anonymousComponentPath($theme.'/views/components');
app('translator')->getLoader()->addPath($fixture.'/lang');
file_put_contents($argv[1].'/cart-changed.html',view()->file($theme.'/views/cart.blade.php',['__livewire'=>$component,'total'=>$component->total,'coupon'=>$component->coupon])->render());
