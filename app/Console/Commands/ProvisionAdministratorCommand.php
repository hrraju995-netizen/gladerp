<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\AdministratorProvisioning;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Throwable;

/**
 * Controlled operator CLI command to bootstrap, grant, or revoke super-administrator access.
 */
final class ProvisionAdministratorCommand extends Command
{
    protected $signature = 'shade:admin:provision
        {action : Provisioning action (bootstrap, grant, revoke)}
        {user_id : Target numeric user ID}
        {--expected-version=0 : Expected administrator_access version (0 for initial bootstrap/grant)}
        {--operator-ref= : Verified operator reference identifier}
        {--approval-ref= : Verified approval reference identifier}';

    protected $description = 'Bootstrap, grant, or revoke Shade ERP super-administrator access for an active MFA-confirmed user.';

    public function handle(Connection $connection): int
    {
        $actionRaw = $this->argument('action');
        $userIdRaw = $this->argument('user_id');
        $versionRaw = $this->option('expected-version');
        $operatorRefRaw = $this->option('operator-ref');
        $approvalRefRaw = $this->option('approval-ref');

        $action = is_string($actionRaw) ? trim($actionRaw) : '';
        if (! in_array($action, ['bootstrap', 'grant', 'revoke'], true)) {
            $this->error('Action must be one of: bootstrap, grant, revoke.');

            return self::FAILURE;
        }

        $userId = filter_var($userIdRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (! is_int($userId)) {
            $this->error('Argument user_id must be a positive integer.');

            return self::FAILURE;
        }

        $expectedVersion = filter_var($versionRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2147483647]]);
        if (! is_int($expectedVersion)) {
            $this->error('Option --expected-version must be a non-negative integer.');

            return self::FAILURE;
        }

        $operatorRef = is_string($operatorRefRaw) ? trim($operatorRefRaw) : '';
        $approvalRef = is_string($approvalRefRaw) ? trim($approvalRefRaw) : '';
        if ($operatorRef === '' || $approvalRef === '') {
            $this->error('Both --operator-ref and --approval-ref are required.');

            return self::FAILURE;
        }

        try {
            $result = (new AdministratorProvisioning($connection))->apply(
                $userId,
                $action,
                $expectedVersion,
                $operatorRef,
                $approvalRef,
            );
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Administrator access %s for user #%s (enabled=%s, version=%d, changed=%s).',
            $action,
            $result['user_id'],
            $result['is_enabled'] ? 'true' : 'false',
            $result['version'],
            $result['changed'] ? 'true' : 'false',
        ));

        return self::SUCCESS;
    }
}
