<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Console;

use App\Models\Server;
use Paymenter\Extensions\Servers\Domains\Data\Environment;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{Offers, RegistrarRegistry};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Services\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites;

/** Enrolls a NameSilo OTE key through the reviewed sandbox enrollment. Running it again with the same key changes
 * nothing; a different key refuses, because sandbox enrollment cannot be changed. */
final class TestEnroll extends TestCommand
{
    protected $signature = 'domains:test-enroll {server : Domains server id} {--staff= : Email of the staff user the review records}
        {--label=Demo NameSilo OTE : Account label staff see} {--upgrade : Verify the retained OTE key for local TEST orders}';
    protected $description = 'Enroll the NameSilo OTE account on a demo or local site; the key is read as JSON from standard input';

    protected function work(Server $server): int
    {
        $staff = $this->staff();
        $bindings = app(AccountBindings::class);
        $input = $this->credentials();
        if (array_keys($input) !== ['api_key']) { throw new TestRefused('standard input must hold only api_key', 'pipe {"api_key": "..."}'); }
        $id = (int) $server->id;
        $account = Account::where('server_id', $id)->first();
        if ($this->option('upgrade')) {
            $this->step = 'upgrading the NameSilo OTE enrollment';
            if (!$account || $account->registrar_key !== 'namesilo' || !Offers::balanceEnrolled($account)) {
                throw new TestRefused('this server has no NameSilo TEST OTE enrollment', 'name the server already enrolled with this OTE key');
            }
            if (config('domains.namesilo_account.environment') !== 'test' || config('domains.namesilo_sandbox_enrollment.enabled') === true
                || !$bindings->hasRegistrar('namesilo') || !app(RegistrarRegistry::class)->localEnrollment('namesilo')) {
                throw new TestRefused('local NameSilo TEST enrollment is unavailable', 'set domains.namesilo_account.environment to test and disable sandbox enrollment before boot');
            }
            if (Offers::balanceOnly($id)) {
                if (!TestConfigure::sameCredentials($server, $input)) {
                    throw new TestRefused('the key differs from the encrypted OTE credentials', 'supply the key retained on this server');
                }
                $review = new StaffSettingsReview((int) $staff->id, $id, null, 'configure',
                    StaffSettingsReview::ticket((int) $staff->id, $id, null, 'configure', StaffSettingsReview::stamp($id, null)),
                    'Upgrade the NameSilo OTE account to TEST from the console');
                $bindings->configure($id, 'namesilo', Environment::Test, $input, $review);
                $this->line('NameSilo TEST account verified and saved. Orders are off.');
                return self::SUCCESS;
            }
        }
        if ($account) {
            TestConfigure::requireSame($server, $account, 'namesilo', $input, $bindings);
            $this->line('NameSilo OTE account already enrolled with this key. Nothing changed.');
            return self::SUCCESS;
        }
        $this->step = 'enrolling the NameSilo OTE key';
        $review = new StaffSettingsReview((int) $staff->id, (int) $server->id, null, 'enroll_sandbox',
            StaffSettingsReview::ticket((int) $staff->id, (int) $server->id, null, 'enroll_sandbox', StaffSettingsReview::stamp((int) $server->id, null)),
            'Enroll the NameSilo OTE account from the console');
        app(StaffSettingsWrites::class)->run($review, ['environment' => 'test', 'label' => (string) $this->option('label'),
            'api_key' => $input['api_key'], 'confirmed' => true]);
        $this->line('NameSilo OTE account enrolled. It reads balances only; customer processing stays off.');
        return self::SUCCESS;
    }
}
