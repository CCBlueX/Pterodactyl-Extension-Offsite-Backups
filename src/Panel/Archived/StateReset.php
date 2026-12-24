<?php

declare(strict_types=1);

namespace OffsiteBackups\Panel\Archived;

use OffsiteBackups\Services\Archives;
use Pterodactyl\Contracts\Nodes\ResetsServerStates;
use Pterodactyl\Models\Node;

final readonly class StateReset implements ResetsServerStates
{
    public function __construct(private ResetsServerStates $inner) {}

    public function reset(Node $node): void
    {
        $this->inner->reset($node);
        app(Archives::class)->nodeRestarted($node);
    }
}
