<?php

namespace App\Console\Commands;

use App\Enums\ProxyAccountStatus;
use App\Models\Device;
use App\Models\ProxyAccount;
use App\Services\Proxy\ProxyAccountManager;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Ends proxy accounts whose data package is used up and applies the
 * fixed-device offline policy (spec §5.3). Scheduled every 30 s
 * (routes/console.php).
 *
 * The gateway enforces the same rules on each login and while sessions run;
 * this keeps the stored status (and the panel) in step and covers accounts
 * nobody is using.
 */
class EnforceProxyAccounts extends Command
{
    protected $signature = 'proxy:enforce';

    protected $description = 'End proxy accounts whose data package is used up and apply the fixed-device offline policy';

    public function handle(ProxyAccountManager $manager): int
    {
        $serviceable = array_fill_keys(Device::query()->serviceable()->pluck('id')->all(), true);
        $changed = 0;

        // Every non-final state: a suspended account can still use up its
        // package through sessions left open.
        ProxyAccount::query()
            ->whereIn('status', [ProxyAccountStatus::Active->value, ProxyAccountStatus::Suspended->value])
            ->chunkById(200, function (Collection $accounts) use ($manager, $serviceable, &$changed): void {
                foreach ($accounts as $account) {
                    if ($manager->enforce($account, $serviceable)) {
                        $changed++;
                    }
                }
            });

        $this->info("{$changed} proxy account(s) changed status.");

        return self::SUCCESS;
    }
}
