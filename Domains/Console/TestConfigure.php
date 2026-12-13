<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Console;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory;

use App\Models\Server;
use Paymenter\Extensions\Servers\Domains\Data\Environment;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Services\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview;

/** Verifies and saves Enom TEST credentials through the reviewed account binding. Running it again with the same
 * credentials changes nothing; different credentials on a configured server refuse. */
final class TestConfigure extends TestCommand
{
    protected $signature = 'domains:test-configure {server : Domains server id} {--staff= : Email of the staff user the review records}';
    protected $description = 'Configure the Enom TEST account on a demo or local site; credentials are read as JSON from standard input';

    protected function work(Server $server): int
    {
        $staff = $this->staff();
        $bindings = app(AccountBindings::class);
        $credentials = $bindings->credentialInput('enom', $this->credentials());
        if ($account = Account::where('server_id', $server->id)->first()) {
            self::requireSame($server, $account, 'enom', $credentials, $bindings);
            $this->line('Enom TEST account already configured with these credentials. Nothing changed.');
            return self::SUCCESS;
        }
        $this->step = 'verifying the Enom TEST credentials';
        $review = new StaffSettingsReview((int) $staff->id, (int) $server->id, null, 'configure',
            StaffSettingsReview::ticket((int) $staff->id, (int) $server->id, null, 'configure', StaffSettingsReview::stamp((int) $server->id, null)),
            'Configure the Enom TEST account from the console');
        $bindings->configure((int) $server->id, 'enom', Environment::Test, $credentials, $review);
        $this->line('Enom TEST account verified and saved. Processing stays off until domains:test-prepare.');
        return self::SUCCESS;
    }

    /** The saved account must be this registrar in TEST with exactly these encrypted credentials. */
    public static function requireSame(Server $server, Account $account, string $registrar, #[\SensitiveParameter] array $credentials, AccountBindings $bindings): void
    {
        $same = $account->registrar_key === $registrar && $account->environment === 'test'
            && $bindings->configurationAvailable((int) $server->id) && self::sameCredentials($server, $credentials);
        if (!$same) {
            throw new TestRefused('server '.$server->id.' already has a different registrar account or credentials',
                'use a fresh Domains server, or review the saved account in the staff panel');
        }
    }

    public static function sameCredentials(Server $server, #[\SensitiveParameter] array $credentials): bool
    {
        $stored = $server->settings()->where('key', SettingsInventory::CREDENTIALS)->first();
        return $stored && $stored->encrypted && json_decode((string) $stored->value, true, 8) === $credentials;
    }
}
