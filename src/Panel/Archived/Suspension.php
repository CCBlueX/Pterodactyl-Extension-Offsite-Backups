<?php

declare(strict_types=1);

namespace OffsiteBackups\Panel\Archived;

use OffsiteBackups\Models\Archive;
use Pterodactyl\Contracts\Servers\TogglesServerSuspension;
use Pterodactyl\Models\Server;

final readonly class Suspension implements TogglesServerSuspension
{
    public function __construct(private TogglesServerSuspension $inner) {}

    public function toggle(Server $server, string $action = self::ACTION_SUSPEND): void
    {
        $archive = Archive::locking($server);

        if ($archive === null) {
            $this->inner->toggle($server, $action);
        } else {
            $archive->update(['suspended' => $action === self::ACTION_SUSPEND]);
        }
    }
}
