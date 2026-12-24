<?php

declare(strict_types=1);

namespace OffsiteBackups\Panel\Archived;

use OffsiteBackups\Models\Archive;
use Pterodactyl\Contracts\Servers\SendsServerPower;
use Pterodactyl\Models\Server;

final readonly class Power implements SendsServerPower
{
    public function __construct(private SendsServerPower $inner) {}

    public function send(Server $server, string $signal): void
    {
        if (in_array($signal, ['start', 'restart'], true)) {
            Archive::refuse($server);
        }

        $this->inner->send($server, $signal);
    }
}
