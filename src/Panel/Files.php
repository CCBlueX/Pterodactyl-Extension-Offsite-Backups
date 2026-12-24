<?php

declare(strict_types=1);

namespace OffsiteBackups\Panel;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use OffsiteBackups\Formats\Contents;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Daemon\DaemonConnection;
use RuntimeException;

final readonly class Files
{
    private const int TIMEOUT = 600;

    private const int MIB = 1024 * 1024;

    /** @return array<string, array{state: string, bytes: int}> */
    public function servers(Node $node): array
    {
        $servers = DaemonConnection::forNode($node)->request('GET', '/api/servers', ['timeout' => 10])->json();

        return collect($servers)->mapWithKeys(static fn (array $server): array => [
            (string) $server['configuration']['uuid'] => ['state' => (string) $server['state'], 'bytes' => (int) ($server['utilization']['disk_bytes'] ?? 0)],
        ])->all();
    }

    public function size(Server $server): int
    {
        return Daemon::server($server)->details()['utilization']['disk_bytes'] ?? 0;
    }

    public function free(Node $node): int
    {
        $size = $node->disk * self::MIB;
        $here = (int) @disk_total_space(storage_path());
        $alike = Node::query()->whereBetween('disk', [(int) ($node->disk * 0.99), (int) ceil($node->disk * 1.01)])->count();

        if ($alike === 1 && abs($here - $size) <= $size * 0.01) {
            return (int) disk_free_space(storage_path());
        }

        $backups = Backup::query()->where('disk', Backup::ADAPTER_WINGS)->whereHas('server', static fn (Builder $query) => $query->where('node_id', $node->id))->sum('bytes');

        return max(0, $size - array_sum(array_column($this->servers($node), 'bytes')) - (int) $backups);
    }

    /**
     * @param  Closure(): void  $beat
     * @return array{0: Contents, 1: list<string>}
     */
    public function contents(Server $server, Closure $beat): array
    {
        $files = 0;
        $bytes = 0;
        $newest = 0;
        $empty = [];
        $folders = [''];

        while (($folder = array_pop($folders)) !== null) {
            $kept = 0;

            foreach ($this->list($server, $folder) as $entry) {
                if ($entry['directory']) {
                    $folders[] = "{$folder}/{$entry['name']}";
                } elseif (in_array($entry['mode'][0], ['S', 'p', 'D'], true)) {
                    continue;
                } else {
                    $files++;
                    $bytes += $entry['symlink'] ? 0 : $entry['size'];
                    $newest = max($newest, (int) strtotime($entry['modified']));
                }

                $kept++;
            }

            if ($kept === 0 && $folder !== '') {
                $empty[] = $folder;
            }

            $beat();
        }

        return [new Contents($files, $bytes, $newest), $empty];
    }

    public function changedAt(Server $server): ?CarbonImmutable
    {
        $newest = collect($this->list($server, ''))->max('modified');

        return $newest !== null ? CarbonImmutable::parse($newest) : null;
    }

    public function deleteAll(Server $server): void
    {
        $names = array_column($this->list($server, ''), 'name');

        if ($names !== []) {
            $this->request($server, 'POST', 'files/delete', ['json' => ['root' => '/', 'files' => $names]]);
        }

        if ($this->list($server, '') !== []) {
            throw new RuntimeException('Wings left files on the node.');
        }
    }

    public function createFolder(Server $server, string $folder): void
    {
        $this->request($server, 'POST', 'files/create-directory', ['json' => ['path' => '/', 'name' => mb_ltrim($folder, '/')]]);
    }

    /** @return list<array{name: string, mode: string, size: int, modified: string, directory: bool, symlink: bool}> */
    private function list(Server $server, string $folder): array
    {
        return $this->request($server, 'GET', 'files/list-directory', ['query' => ['directory' => $folder === '' ? '/' : $folder]]);
    }

    /** @param array<string, mixed> $options */
    private function request(Server $server, string $method, string $path, array $options): mixed
    {
        return DaemonConnection::forNode($server->node)->request($method, "/api/servers/{$server->uuid}/{$path}", $options + ['timeout' => self::TIMEOUT])->json();
    }
}
