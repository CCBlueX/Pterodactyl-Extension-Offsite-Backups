<?php

declare(strict_types=1);

namespace OffsiteBackups\Console;

use Illuminate\Console\Command;
use OffsiteBackups\Models\Archive;
use OffsiteBackups\Services\Archives;
use OffsiteBackups\Settings;
use OffsiteBackups\Transfers\Worker;

final class ArchivesCommand extends Command
{
    private const int SECONDS = 50;

    private const int WAIT = 5;

    protected $signature = 'offsite-backups:archives';

    protected $description = 'Archive waiting servers and bring archived ones back, one per node at a time.';

    public function handle(Archives $archives, Worker $worker, Settings $settings): int
    {
        ini_set('memory_limit', '512M');
        set_time_limit(0);

        $until = time() + self::SECONDS;

        while (Archive::query()->whereIn('status', Archive::OPEN)->exists()) {
            if ($archives->advance() || (! $settings->dedicatedWorker() && $worker->work(once: true))) {
                continue;
            }

            if (time() >= $until) {
                break;
            }

            sleep(self::WAIT);
        }

        return self::SUCCESS;
    }
}
