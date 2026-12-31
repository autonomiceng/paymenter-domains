<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Real read adapter, synthetic transport only.
function storefrontTransferReader(object $state): \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings
{
    $registry = new Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
    $verifier = new class implements Paymenter\Extensions\Servers\Domains\Contracts\AccountVerifier {
        public function verify($environment, #[SensitiveParameter] array $credentials): string { return $credentials['token']; }
    };
    $wire = new class($state) implements Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\Transport {
        public function __construct(private object $state) {}
        public function send($environment, $command, #[SensitiveParameter] array $parameters,
            #[SensitiveParameter] string $uid, #[SensitiveParameter] string $token, int $timeoutMs): string
        {
            $this->state->calls++;
            return '<interface-response><Command>'.$command->value.'</Command><ErrCount>0</ErrCount><Done>true</Done><Domains><Domain><Name>transfer-placeholder.com</Name><RRPCode>211</RRPCode><IsPremium>0</IsPremium><IsPlatinum>0</IsPlatinum><IsEAP>0</IsEAP><Properties><Transferable>'.($this->state->transferable??'true').'</Transferable></Properties></Domain></Domains></interface-response>';
        }
    };
    $registry->register('enom', ['token'], $verifier, static function ($binding, $credentials) use ($wire, $state) {
        if ($state->fail) { throw new RuntimeException('Enom account-private-key vendor diagnostic'); }
        return new Paymenter\Extensions\Servers\Domains\Registrars\Enom\Driver(
            new Paymenter\Extensions\Servers\Domains\Registrars\Enom\ReadAdapter($binding, $credentials['token'], 'synthetic', $wire), ['com']);
    });
    return new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings($registry);
}

/** A real Enom read context and parser with an offline availability response. */
function storefrontAvailableEnom(
    \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings $bindings,
    \Paymenter\Extensions\Servers\Domains\Data\AccountBinding $binding,
): object {
    $wire = new class implements \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\Transport {
        public int $calls = 0;
        public function send($environment, $command, array $parameters, string $uid, string $token, int $timeoutMs): string
        {
            same('Check', $command->value, 'Quota fixture makes only an availability lookup');
            $this->calls++;
            $name = htmlspecialchars($parameters['SLD'].'.'.$parameters['TLD']);
            return '<interface-response><Command>Check</Command><ErrCount>0</ErrCount><Done>true</Done>'
                .'<Domains><Domain><Name>'.$name.'</Name><RRPCode>210</RRPCode><IsPremium>0</IsPremium>'
                .'<IsPlatinum>0</IsPlatinum><IsEAP>0</IsEAP></Domain></Domains></interface-response>';
        }
    };
    $registry = (new ReflectionProperty($bindings, 'registry'))->getValue($bindings);
    $registry->registerBoundReader($binding, static fn ($bound, $credentials) => new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Driver(
        new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\ReadAdapter($bound, $credentials['token'], 'synthetic', $wire), ['com']));
    return $wire;
}
