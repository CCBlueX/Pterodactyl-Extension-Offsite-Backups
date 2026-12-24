<?php

declare(strict_types=1);

namespace OffsiteBackups\Tests;

use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Application;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use OffsiteBackups\Formats\Gzip;
use OffsiteBackups\Services\Links;
use OffsiteBackups\Services\Streamer;
use OffsiteBackups\Tests\Unit\Tar;
use Pterodactyl\Contracts\Backups\CompletesBackups;
use Pterodactyl\Contracts\Backups\RestoresBackupStatuses;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;

final class Wings
{
    /** @var array<string, string|array{link: string}|null> */
    public array $files = [];

    public string $state = 'offline';

    public bool $suspended = false;

    /** @var array<string, string> */
    public array $backups = [];

    /** @var list<string> */
    public array $log = [];

    /** @var array<string, int> */
    public array $failures = [];

    public bool $completesBackups = true;

    public bool $reportsRestores = true;

    /** @var (Closure(string): void)|null */
    public ?Closure $before = null;

    /** @var list<string> */
    public array $hidden = [];

    public int $modified = 1_700_000_000;

    public function __construct(private readonly Application $app) {}

    public function answer(Request $request): PromiseInterface
    {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $uuid = preg_match('#^/api/servers/([0-9a-f-]{36})#', $path, $match) === 1 ? $match[1] : null;
        $rest = $uuid === null ? $path : mb_substr($path, mb_strlen("/api/servers/{$uuid}"));
        $name = $request->method().' '.preg_replace('#[0-9a-f-]{36}#', '*', $rest);
        $this->log[] = $name;

        if ($this->before !== null) {
            ($this->before)($name);
        }

        if (($this->failures[$name] ?? 0) > 0) {
            $this->failures[$name]--;

            return Http::response(['error' => 'It broke.'], 500);
        }

        return match (true) {
            $rest === '/api/servers' => Http::response(Server::query()->toBase()->pluck('uuid')->map(fn (string $id): array => ['state' => $this->state, 'utilization' => ['disk_bytes' => $this->size()], 'configuration' => ['uuid' => $id]])->all()),
            $name === 'GET ' => Http::response(['state' => $this->state, 'is_suspended' => $this->suspended, 'utilization' => ['disk_bytes' => $this->size()]]),
            $name === 'POST /sync' => $this->sync((string) $uuid),
            $name === 'POST /power' => Http::response(null, 202),
            $name === 'POST /backup' => $this->backUp($request),
            $name === 'GET /download/backup' => Http::response($this->backups[$this->claim((string) $query['token'])] ?? '', isset($this->backups[$this->claim((string) $query['token'])]) ? 200 : 404),
            $name === 'DELETE /backup/*' => $this->deleteBackup(basename($rest)),
            $name === 'POST /backup/*/restore' => $this->restore($request, explode('/', $rest)[2]),
            $name === 'GET /files/list-directory' => Http::response($this->list(mb_trim((string) $query['directory'], '/'))),
            $name === 'POST /files/delete' => $this->delete($request['files']),
            $name === 'POST /files/create-directory' => $this->createFolder(mb_trim("{$request['path']}/{$request['name']}", '/')),
            default => Http::response(['error' => "Unknown request {$name}."], 404),
        };
    }

    public function count(string $request): int
    {
        return count(array_keys($this->log, $request, true));
    }

    private function size(): int
    {
        return array_sum(array_map(static fn (mixed $content): int => is_string($content) ? mb_strlen($content, '8bit') : 0, $this->files));
    }

    private function sync(string $uuid): PromiseInterface
    {
        $this->suspended = Server::query()->toBase()->where('uuid', $uuid)->value('status') === Server::STATUS_SUSPENDED;

        return Http::response(null, 204);
    }

    private function backUp(Request $request): PromiseInterface
    {
        $ignored = array_filter(explode("\n", $request['ignore'] !== '' ? $request['ignore'] : (string) ($this->files['.pteroignore'] ?? '')), static fn (string $line): bool => $line !== '' && $line[0] !== '#');
        $tar = new Tar;

        foreach ($this->files as $path => $content) {
            if ($content !== null && ! in_array(explode('/', $path)[0], $ignored, true)) {
                is_array($content) ? $tar->file($path, '', '2', $content['link']) : $tar->file($path, $content);
            }
        }

        $archive = (string) gzencode($tar->end());

        if ($this->completesBackups) {
            $this->backups[$request['uuid']] = $archive;
            $backup = Backup::query()->where('uuid', $request['uuid'])->firstOrFail();
            $this->app->make(CompletesBackups::class)->complete($backup, ['successful' => true, 'checksum' => sha1($archive), 'checksum_type' => 'sha1', 'size' => mb_strlen($archive, '8bit')]);
        }

        return Http::response(null, 202);
    }

    private function deleteBackup(string $uuid): PromiseInterface
    {
        $known = isset($this->backups[$uuid]);
        unset($this->backups[$uuid]);

        return Http::response($known ? null : ['error' => 'not found'], $known ? 204 : 404);
    }

    private function restore(Request $request, string $uuid): PromiseInterface
    {
        $link = $this->app->make(Links::class)->consume(basename($request['download_url']), null);
        $this->unpack(implode('', iterator_to_array(Gzip::inflate($this->app->make(Streamer::class)->stream($link->copy)), false)));

        if ($this->reportsRestores) {
            $this->app->make(RestoresBackupStatuses::class)->restoreStatus($uuid, Node::query()->firstOrFail(), true);
        }

        return Http::response(null, 202);
    }

    private function unpack(string $tar): void
    {
        for ($offset = 0; mb_trim($name = mb_substr($tar, $offset, 100, '8bit'), "\0") !== ''; $offset += 512 + (int) ceil($size / 512) * 512) {
            $size = (int) octdec(mb_trim(mb_substr($tar, $offset + 124, 11, '8bit')));
            $this->files[mb_trim($name, "\0")] = $tar[$offset + 156] === '2'
                ? ['link' => mb_trim(mb_substr($tar, $offset + 157, 100, '8bit'), "\0")]
                : mb_substr($tar, $offset + 512, $size, '8bit');
        }
    }

    /** @return list<array<string, mixed>> */
    private function list(string $folder): array
    {
        $entries = [];

        foreach ($this->files as $path => $content) {
            $inside = $folder === '' ? $path : (str_starts_with($path, "{$folder}/") ? mb_substr($path, mb_strlen($folder) + 1) : '');

            if ($inside === '' || in_array($path, $this->hidden, true)) {
                continue;
            }

            [$name, $deeper] = [...explode('/', $inside, 2), null];
            $directory = $deeper !== null || $content === null;
            $entries[$name] = [
                'name' => $name,
                'mode' => $directory ? 'drwxr-xr-x' : (is_array($content) ? 'Lrwxrwxrwx' : '-rw-r--r--'),
                'size' => is_string($content) && ! $directory ? mb_strlen($content, '8bit') : 4096,
                'modified' => date(DATE_RFC3339, $this->modified),
                'directory' => $directory,
                'symlink' => ! $directory && is_array($content),
            ];
        }

        return array_values($entries);
    }

    /** @param list<string> $names */
    private function delete(array $names): PromiseInterface
    {
        $this->files = array_filter($this->files, static fn (string $path): bool => ! in_array(explode('/', $path)[0], $names, true), ARRAY_FILTER_USE_KEY);

        return Http::response(null, 204);
    }

    private function createFolder(string $folder): PromiseInterface
    {
        $this->files[$folder] ??= null;

        return Http::response(null, 204);
    }

    private function claim(string $token): string
    {
        return json_decode((string) base64_decode(strtr(explode('.', $token)[1], '-_', '+/'), true), true)['backup_uuid'];
    }
}
