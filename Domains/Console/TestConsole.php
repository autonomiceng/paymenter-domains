<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Console;

use App\Models\Server;
use Paymenter\Extensions\Servers\Domains\Models\Account;

/** Shared refusal and output handling for installed TEST commands. */
abstract class TestConsole extends \Illuminate\Console\Command
{
    /** Register console commands without booting runtime hooks or schedules. */
    public static function register(): void
    {
        \Illuminate\Console\Application::starting(static function ($console): void {
            foreach ([TestConfigure::class, TestEnroll::class, TestPrepare::class, TestRefresh::class,
                TestReadiness::class, TestProof::class, TestFacts::class, TestPurchase::class] as $command) {
                $console->resolve($command);
            }
        });
    }

    protected string $step = 'checking the site';

    abstract protected function runTest(): int;

    final public function handle(): int
    {
        try {
            if (app()->environment('production')) {
                throw new TestRefused('this site runs in production', 'run TEST setup only on a demo or local site');
            }
            if (config('domains.enom_identity.environment') !== 'test') {
                throw new TestRefused('domains.enom_identity.environment is not test', 'set it to test in the site config and run again');
            }
            return $this->runTest();
        } catch (TestRefused $refused) {
            $this->writeRefusal($refused->getMessage());
        } catch (\DomainException|\InvalidArgumentException $refused) {
            // Domains refusals are fixed text without credentials or provider replies.
            // A refused key fails again on a plain retry; name what to check, as the account page does.
            $fix = $refused->getMessage() === \Paymenter\Extensions\Servers\Domains\Contracts\CredentialAuthenticator::REFUSED
                ? 'check the key, its account type and any IP limit set on it, then run the command again' : 'resolve that, then run the command again';
            $this->writeRefusal('Refused while '.$this->step.': '.rtrim($refused->getMessage(), '.').'. Fix: '.$fix.'.');
        } catch (\Throwable $error) {
            report($error);
            $this->writeRefusal('Refused while '.$this->step.': unexpected error, recorded in the application log. Fix: read the log entry, then run the command again.');
        }
        return self::FAILURE;
    }

    protected function testServer(int $id): Server
    {
        $server = Server::find($id);
        if (!$server || $server->extension !== 'Domains' || !$server->enabled) {
            throw new TestRefused('the server id given is not an enabled Domains server', 'name the id of an enabled Domains server');
        }
        if (\Illuminate\Support\Facades\Schema::hasTable((new Account)->getTable()) && Account::where('server_id', $server->id)->where('environment', '!=', 'test')->exists()) {
            throw new TestRefused('server '.$server->id.' holds a live registrar account', 'use a server whose account is in the TEST environment');
        }
        return $server;
    }

    private function writeRefusal(string $text): void
    { $this->getOutput()->getErrorStyle()->writeln($text); }
}
