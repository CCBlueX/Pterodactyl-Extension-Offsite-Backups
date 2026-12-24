<?php

declare(strict_types=1);

namespace OffsiteBackups\Panel\Archived;

use OffsiteBackups\Models\Archive;
use Pterodactyl\Contracts\Servers\TogglesServerInstallStatus;
use Pterodactyl\Models\Server;

final readonly class InstallStatus implements TogglesServerInstallStatus
{
    public function __construct(private TogglesServerInstallStatus $inner) {}

    public function toggle(Server $server): void
    {
        Archive::refuse($server);

        $this->inner->toggle($server);
    }
}
