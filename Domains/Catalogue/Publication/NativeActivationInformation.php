<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue\Publication;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory;
use App\Models\Product;
/** Publication holds the product lock. Initialize once and upgrade the previous default once, then preserve staff customization. */
final class NativeActivationInformation
{
    /** The earlier default, replaced on products that still use it unchanged. */
    private const PREVIOUS= <<<'BLADE'
Your domain registration or transfer is in progress. Registrations usually finish within minutes.

Transfers can take several days. We may ask for the auth code from your current registrar.

See the domain status and manage your domain on the [service page]({{ route('services.show', $service) }}).
BLADE;
    public const TEXT= <<<'BLADE'
@if ($service->product->settings()->where('key', 'domains_action')->value('value') === 'transfer')
Your domain transfer is in progress. Transfers can take several days. We may ask for the auth code from your current registrar.
@else
Your domain registration is in progress. Registrations usually finish within minutes.
@endif

See the domain status and manage your domain on the [service page]({{ route('services.show', $service) }}).
BLADE;
    public static function initialize(Product $product): void
    {
        $key=SettingsInventory::INITIALIZED;$upgraded=SettingsInventory::UPGRADED;
        $mark=static fn(string $name)=>$product->settings()->create(['key'=>$name,'value'=>'1','type'=>'string','encrypted'=>false]);
        $marked=$product->settings()->whereIn('key',[$key,$upgraded])->pluck('key');
        // Staff may put the previous default back later; that choice stays.
        if(!$marked->contains($upgraded)){
            if($product->email_template===self::PREVIOUS){$product->email_template=self::TEXT;}
            $mark($upgraded);
        }
        if($marked->contains($key)){return;}
        if($product->email_template===null){$product->email_template=self::TEXT;}
        $mark($key);
    }
}
