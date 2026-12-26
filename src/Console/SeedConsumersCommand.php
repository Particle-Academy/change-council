<?php

declare(strict_types=1);

namespace ChangeCouncil\Console;

use ChangeCouncil\Consumers\ConsumerSeed;
use Illuminate\Console\Command;

final class SeedConsumersCommand extends Command
{
    protected $signature = 'council:seed-consumers';

    protected $description = 'Seed the configured members (idempotent; never overwrites an owner-set silence policy)';

    public function handle(): int
    {
        if (ConsumerSeed::rows() === []) {
            $this->info('consumers: nothing configured. Set council.members, or council.members_file (env COUNCIL_MEMBERS_FILE).');

            return 0;
        }
        $result = ConsumerSeed::seed();
        $this->info("consumers: {$result['created']} created, {$result['updated']} updated");

        return 0;
    }
}
