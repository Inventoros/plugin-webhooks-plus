<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Console;

use Illuminate\Console\Command;
use Inventoros\Plugins\WebhooksPlus\Services\RetentionService;

/**
 * Applies every organization's Webhooks+ delivery log retention. Scheduled
 * nightly; safe to run by hand.
 */
final class PruneCommand extends Command
{
    protected $signature = 'webhooks-plus:prune {--organization= : Only this organization id}';

    protected $description = 'Delete webhook delivery log rows and Webhooks+ records older than each organization\'s retention setting';

    public function handle(RetentionService $retention): int
    {
        $only = $this->option('organization');
        $organizations = $only !== null ? [(int) $only] : $retention->organizations();

        foreach ($organizations as $organizationId) {
            $result = $retention->prune($organizationId);
            $this->line("Organization {$organizationId}: {$result['deliveries']} deliveries, {$result['attempts']} attempts, {$result['replays']} replay records removed.");
        }

        return self::SUCCESS;
    }
}
