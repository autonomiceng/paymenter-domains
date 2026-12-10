<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// AE reads time() in these namespaces, including the folders its classes move into. A paired case that sets
// $GLOBALS['pairedAeClock'] makes AE follow the Domains fixture clock, so fixture renewal dates never expire against the
// wall clock. Require this before ae-pair.php boots AE.
namespace Paymenter\Extensions\Gateways\AeStripe {
    function time(): int { return \pairedAeTime(); }
}
namespace Paymenter\Extensions\Gateways\AeStripe\Concerns {
    function time(): int { return \pairedAeTime(); }
}
namespace Paymenter\Extensions\Gateways\AeStripe\Payments {
    function time(): int { return \pairedAeTime(); }
}
namespace Paymenter\Extensions\Gateways\AeStripe\Stripe {
    function time(): int { return \pairedAeTime(); }
}
namespace Paymenter\Extensions\Gateways\AeStripe\Receipts {
    function time(): int { return \pairedAeTime(); }
}
namespace Paymenter\Extensions\Gateways\AeStripe\AutoPay {
    function time(): int { return \pairedAeTime(); }
}
namespace Paymenter\Extensions\Gateways\AeStripe\Cards {
    function time(): int { return \pairedAeTime(); }
}
namespace Paymenter\Extensions\Gateways\AeStripe\Notices {
    function time(): int { return \pairedAeTime(); }
}
namespace Paymenter\Extensions\Gateways\AeStripe\Adoption {
    function time(): int { return \pairedAeTime(); }
}
namespace Paymenter\Extensions\Gateways\AeStripe\Subscriptions {
    function time(): int { return \pairedAeTime(); }
}
namespace {
    function pairedAeTime(): int
    {
        $clock = $GLOBALS['pairedAeClock'] ?? null;
        return $clock instanceof \Paymenter\Extensions\Servers\Domains\Contracts\Clock ? $clock->now()->getTimestamp() : \time();
    }
}
