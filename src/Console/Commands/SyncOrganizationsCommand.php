<?php

declare(strict_types=1);

namespace AvonezAuthClient\Console\Commands;

use AvonezAuthClient\AvonezAuthClient;
use AvonezAuthClient\Exceptions\AvonezException;
use Illuminate\Console\Command;

/**
 * Mirror the platform's organizations with the machine-to-machine client.
 *
 * Reading every organization needs no person signed in, so it belongs on a
 * schedule rather than in a request.
 */
class SyncOrganizationsCommand extends Command
{
    protected $signature = 'avonez:sync-organizations
        {--type= : Only third_party, first_party, internal or personal organizations}
        {--status= : Only active, suspended or pending organizations}
        {--search= : Match the name or slug}
        {--per-page= : Organizations per page, 1-200}';

    protected $description = 'Synchronize every Avonez organization into the local organizations table';

    public function handle(AvonezAuthClient $client): int
    {
        $filters = array_filter([
            'type' => $this->option('type'),
            'status' => $this->option('status'),
            'search' => $this->option('search'),
            'per_page' => $this->option('per-page'),
        ], fn (mixed $value): bool => $value !== null && $value !== '');

        try {
            $synced = $client->syncOrganizations($filters);
        } catch (AvonezException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info(sprintf(
            'Synchronized %d %s.',
            $synced,
            $synced === 1 ? 'organization' : 'organizations',
        ));

        return self::SUCCESS;
    }
}
