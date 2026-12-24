<?php

declare(strict_types=1);

namespace OffsiteBackups\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use OffsiteBackups\Http\Presenters\CopyPresenter;
use OffsiteBackups\Models\Archive;
use OffsiteBackups\Panel\Files;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;

final readonly class OfflineServers
{
    private const int PER_PAGE = 25;

    public function __construct(private Files $files) {}

    /** @return array{data: list<array<string, mixed>>, meta: array{page: int, per_page: int, total: int}, unreachable: list<string>} */
    public function page(int $page): array
    {
        $sizes = [];
        $unreachable = [];

        foreach (Node::query()->orderBy('name')->get() as $node) {
            try {
                foreach ($this->files->servers($node) as $uuid => $server) {
                    if (in_array($server['state'], ['offline', 'stopped'], true)) {
                        $sizes[$uuid] = $server['bytes'];
                    }
                }
            } catch (DaemonConnectionException) {
                $unreachable[] = $node->name;
            }
        }

        $archived = Archive::query()->whereIn('status', ['archived', ...Archive::OPEN])->pluck('server_uuid');
        $known = Server::query()->toBase()->whereIn('uuid', array_keys($sizes))->whereNotIn('uuid', $archived)
            ->where(static fn ($query) => $query->whereNull('status')->orWhere('status', Server::STATUS_SUSPENDED))
            ->pluck('uuid')->flip()->all();
        $sizes = array_intersect_key($sizes, $known);
        arsort($sizes);
        $shown = array_slice($sizes, (max(1, $page) - 1) * self::PER_PAGE, self::PER_PAGE, true);

        $servers = Server::query()->without('allocation')->with(['user', 'node'])->whereIn('uuid', array_keys($shown))
            ->withMax(['activity as last_activity' => static fn (Builder $query) => $query->where('event', 'not like', 'server:backup.%')], 'timestamp')
            ->withMax(['activity as last_run' => static fn (Builder $query) => $query->whereIn('event', ['server:power.start', 'server:power.restart'])], 'timestamp')
            ->get()->keyBy('uuid');

        return [
            'data' => array_map(fn (string $uuid, int $bytes): array => $this->present($servers[$uuid], $bytes), array_keys($shown), $shown),
            'meta' => ['page' => max(1, $page), 'per_page' => self::PER_PAGE, 'total' => count($sizes)],
            'unreachable' => $unreachable,
        ];
    }

    /** @return array<string, mixed> */
    private function present(Server $server, int $bytes): array
    {
        $run = $server->getAttribute('last_run') ?? rescue(fn () => $this->files->changedAt($server), report: false);
        $activity = $server->getAttribute('last_activity');

        return [
            'id' => $server->id,
            'name' => $server->name,
            'owner' => $server->user->username,
            'node' => $server->node->name,
            'suspended' => $server->isSuspended(),
            'bytes' => $bytes,
            'last_activity' => $activity !== null ? CopyPresenter::date(CarbonImmutable::parse($activity)) : null,
            'last_run' => $run !== null ? CopyPresenter::date(CarbonImmutable::parse($run)) : null,
        ];
    }
}
