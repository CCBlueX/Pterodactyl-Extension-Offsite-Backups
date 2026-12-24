<?php

declare(strict_types=1);

namespace OffsiteBackups\Panel\Archived;

use OffsiteBackups\Models\Archive;
use Pterodactyl\Contracts\Servers\ReinstallsServers;
use Pterodactyl\Models\Server;

final readonly class Reinstall implements ReinstallsServers
{
    public function __construct(private ReinstallsServers $inner) {}

    public function reinstall(Server $server): Server
    {
        Archive::refuse($server);

        return $this->inner->reinstall($server);
    }
}
