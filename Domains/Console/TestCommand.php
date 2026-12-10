<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Console;

use App\Models\{Server, User};
use Paymenter\Extensions\Servers\Domains\Models\Account;

/**
 * Registrar TEST setup from the console, for demo and local sites only. Each command refuses on a production site,
 * outside the TEST identity, or on a server that is not an enabled Domains server, and every refusal names its fix.
 * Commands change only staff settings through the reviewed Domains writers; they create no domain, order or invoice.
 */
abstract class TestCommand extends \Illuminate\Console\Command
{
    /** The step a refusal names. */
    protected string $step = 'checking the site';

    abstract protected function work(Server $server): int;

    final public function handle(): int
    {
        try {
            if (app()->environment('production')) {
                throw new TestRefused('this site runs in production', 'run TEST setup only on a demo or local site');
            }
            if (config('domains.enom_identity.environment') !== 'test') {
                throw new TestRefused('domains.enom_identity.environment is not test', 'set it to test in the site config and run again');
            }
            $server = Server::find((int) $this->argument('server'));
            if (!$server || $server->extension !== 'Domains' || !$server->enabled) {
                throw new TestRefused('server '.$this->argument('server').' is not an enabled Domains server', 'name the id of an enabled Domains server');
            }
            if (Account::where('server_id', $server->id)->where('environment', '!=', 'test')->exists()) {
                throw new TestRefused('server '.$server->id.' holds a live registrar account', 'use a server whose account is in the TEST environment');
            }
            return $this->work($server);
        } catch (TestRefused $refused) {
            $this->writeRefusal($refused->getMessage());
        } catch (\DomainException|\InvalidArgumentException $refused) {
            // Domains refusals are fixed text without credentials or provider replies.
            $this->writeRefusal('Refused while '.$this->step.': '.rtrim($refused->getMessage(), '.').'. Fix: resolve that, then run the command again.');
        } catch (\Throwable $error) {
            report($error);
            $this->writeRefusal('Refused while '.$this->step.': unexpected error, recorded in the application log. Fix: read the log entry, then run the command again.');
        }
        return self::FAILURE;
    }

    protected function enomAccount(Server $server): Account
    {
        $account = Account::where('server_id', $server->id)->where('registrar_key', 'enom')->first();
        if (!$account) {
            throw new TestRefused('server '.$server->id.' has no Enom TEST account, which prepare, refresh and readiness read', 'run domains:test-configure first');
        }
        return $account;
    }

    protected function staff(): User
    {
        $users = User::where('email', (string) $this->option('staff'))->limit(2)->get();
        if ($users->count() !== 1) {
            throw new TestRefused('no single staff user has the email given with --staff', 'pass --staff=<email> of a staff user with Domains settings permissions');
        }
        return $users->first();
    }

    /** Credentials come from standard input only, never from arguments the process list shows. */
    protected function credentials(): array
    {
        $this->step = 'reading credentials';
        $stream = $this->input instanceof \Symfony\Component\Console\Input\StreamableInputInterface ? $this->input->getStream() : null;
        try { $input = json_decode((string) stream_get_contents($stream ?? STDIN, 65536), true, 4, JSON_THROW_ON_ERROR); }
        catch (\JsonException) { $input = null; }
        if (!is_array($input) || array_is_list($input)) {
            throw new TestRefused('standard input is not a JSON object of credentials', 'pipe one JSON object with the registrar credential fields');
        }
        return $input;
    }

    private function writeRefusal(string $text): void
    { $this->getOutput()->getErrorStyle()->writeln($text); }
}

