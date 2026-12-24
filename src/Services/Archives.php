<?php

declare(strict_types=1);

namespace OffsiteBackups\Services;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OffsiteBackups\Models\Archive;
use OffsiteBackups\Models\Destination;
use OffsiteBackups\Models\Restore;
use OffsiteBackups\Panel\Files;
use OffsiteBackups\Panel\Panel;
use OffsiteBackups\Settings;
use OffsiteBackups\Support\Backoff;
use OffsiteBackups\Transfers\Permanent;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

final readonly class Archives
{
    private const int STALE_MINUTES = 15;

    private const int BEAT_SECONDS = 5;

    private const int MIB = 1024 * 1024;

    private const int SPARE_BYTES = 1024 * self::MIB;

    private const string TOO_BIG = 'The files need more disk space than the server is allowed. An administrator has to raise its disk limit first.';

    private const array FAILURES = [
        'queued' => 'The node of the server could not be reached.',
        'backing_up' => 'The node could not back up the server.',
        'copying' => 'The backup could not be copied off-site.',
        'checking' => 'The off-site copy could not be checked.',
        'deleting' => 'The files could not be removed from the node.',
        'undoing' => 'The server could not be unlocked yet.',
        'recover_queued' => 'The files could not be brought back.',
        'recovering' => 'The files could not be brought back.',
    ];

    public function __construct(
        private Panel $panel,
        private Files $files,
        private Copies $copies,
        private Streamer $streamer,
        private Restorer $restorer,
        private Settings $settings,
    ) {}

    public static function destination(): ?Destination
    {
        return Destination::query()->where('is_default', true)->where('status', '!=', 'paused')->first();
    }

    public function archive(Server $server, User $user): Archive
    {
        if (self::destination() === null) {
            throw new ConflictHttpException('There is no off-site storage to archive to.');
        }

        if (! $user->root_admin && $server->isSuspended()) {
            throw new ConflictHttpException('This server is suspended.');
        }

        if (! $user->root_admin && ! Allowance::for($server)['enabled']) {
            throw new ConflictHttpException('Off-site storage is turned off for this server.');
        }

        $this->readySize($server);

        return DB::transaction(static function () use ($server, $user): Archive {
            Server::query()->whereKey($server->id)->lockForUpdate()->firstOrFail();

            if (Archive::query()->where('server_id', $server->id)->whereIn('status', ['queued', ...Archive::LOCKED])->exists()) {
                throw new ConflictHttpException('This server is already archived or about to be.');
            }

            Archive::query()->where('server_id', $server->id)->where('status', 'failed')->delete();

            return Archive::query()->create([
                'server_id' => $server->id,
                'server_uuid' => $server->uuid,
                'server_name' => $server->name,
                'user_id' => $user->id,
                'status' => 'queued',
            ]);
        });
    }

    public function recover(Archive $archive, User $user): void
    {
        if ($archive->suspended && ! $user->root_admin) {
            throw new ConflictHttpException('This server is suspended.');
        }

        if ($archive->server_id === null || ! $this->move($archive, ['archived'], 'recover_queued', ['user_id' => $user->id, 'error' => null, 'cause' => null])) {
            throw new ConflictHttpException('This server is not archived.');
        }
    }

    public function cancel(Archive $archive): void
    {
        $done = Archive::query()->whereKey($archive->id)->where('status', 'queued')->whereNull('heartbeat_at')->delete() === 1
            || $this->move($archive, ['recover_queued'], 'archived')
            || $this->move($archive, Archive::CANCELLABLE, 'undoing', ['error' => null, 'cause' => null]);

        if (! $done) {
            throw new ConflictHttpException('It is too late to cancel this.');
        }
    }

    public function delete(Archive $archive): void
    {
        $held = $archive->server_id === null ? Archive::ACTIVE : ['queued', ...Archive::LOCKED];

        if (in_array($archive->status, $held, true)) {
            throw new ConflictHttpException('This archive is in use. Bring its server back, or delete the server first.');
        }

        $this->copies->deleteOf($archive);
        $archive->delete();
    }

    public function startNow(Archive $archive): void
    {
        if (count($archive->folders ?? []) < 500) {
            $this->advance($archive);
        }
    }

    public function advance(?Archive $only = null): bool
    {
        $archive = $this->claim($only);

        if ($archive === null) {
            return false;
        }

        $status = $archive->status;

        try {
            match ($status) {
                'queued' => $this->start($archive),
                'backing_up' => $this->copyBackup($archive),
                'copying' => $this->awaitCopy($archive),
                'checking' => $this->check($archive),
                'deleting' => $this->clear($archive),
                'undoing' => $this->undo($archive),
                'recover_queued' => $this->bringBack($archive),
                'recovering' => $this->restored($archive, false),
            };
        } catch (Throwable $exception) {
            $this->failed($archive, $exception);
        } finally {
            Archive::query()->whereKey($archive->id)->update(['heartbeat_at' => null]);
        }

        return Archive::query()->whereKey($archive->id)->value('status') !== $status;
    }

    public function restored(Archive $archive, bool $successful): void
    {
        if ($successful) {
            $this->move($archive, ['recovering', 'archived', 'recover_queued'], 'recovered');
        } elseif ($this->move($archive, ['recovering'], 'archived', ['error' => self::FAILURES['recovering']])) {
            $this->abandonRestores($archive);
        }

        $server = $archive->server;

        if ($server !== null && ($archive->suspended || in_array($archive->status, Archive::LOCKED, true))) {
            $this->panel->setStatus($server, Server::STATUS_SUSPENDED);
            rescue(fn () => $this->panel->sync($server));
        }
    }

    public function nodeRestarted(Node $node): void
    {
        $archives = Archive::query()->with('server')
            ->whereIn('status', ['backing_up', 'recovering'])
            ->whereHas('server', static fn (Builder $query) => $query->where('node_id', $node->id))
            ->get();

        foreach ($archives as $archive) {
            if ($archive->status === 'backing_up') {
                $this->move($archive, ['backing_up'], 'undoing', ['error' => 'The node restarted during the backup.']);
            } elseif ($this->move($archive, ['recovering'], 'archived', ['error' => 'The node restarted while the files came back.'])) {
                $this->panel->setStatus($archive->server, Server::STATUS_SUSPENDED);
                $this->abandonRestores($archive);
            }
        }
    }

    private function claim(?Archive $only): ?Archive
    {
        return DB::transaction(static function () use ($only): ?Archive {
            $now = CarbonImmutable::now();
            $stale = $now->subMinutes(self::STALE_MINUTES);
            $busy = [];

            $open = Archive::query()->with('server')->whereIn('status', Archive::OPEN)->orderBy('updated_at')->orderBy('id')->lockForUpdate()->get()
                ->sortBy(static fn (Archive $archive): int => (int) array_search($archive->status, Archive::OPEN, true));

            foreach ($open as $archive) {
                $node = $archive->server->node_id ?? 0;

                if (isset($busy[$node])) {
                    continue;
                }

                $busy[$node] = true;

                if ($only !== null && $archive->isNot($only)) {
                    continue;
                }

                if ($archive->heartbeat_at?->gt($stale) || $archive->next_attempt_at?->gt($now) || ($archive->status === 'recovering' && $archive->updated_at->gt($stale))) {
                    continue;
                }

                Archive::query()->whereKey($archive->id)->update(['heartbeat_at' => $now]);

                return $archive->fresh(['server', 'copy.destination', 'user']);
            }

            return null;
        });
    }

    private function start(Archive $archive): void
    {
        $server = $archive->server;

        if ($server === null) {
            $archive->delete();

            return;
        }

        if ($this->files->free($server->node) < $this->readySize($server) + self::SPARE_BYTES) {
            throw new ConflictHttpException('The node does not have enough free disk space for the backup.');
        }

        if (! $this->move($archive, ['queued'], 'backing_up', ['suspended' => $server->isSuspended()])) {
            return;
        }

        $this->panel->lock($server);

        if (! $this->panel->isOffline($server)) {
            throw new ConflictHttpException('The server was started before it could be archived.');
        }

        $this->panel->initiateArchiveBackup($server, $archive->backupName());
    }

    private function copyBackup(Archive $archive): void
    {
        $server = $this->serverOf($archive);
        $backup = $this->panel->archiveBackup($server, $archive->backupName());

        if ($backup === null || ($backup->completed_at !== null && ! $backup->is_successful)) {
            throw new Permanent(self::FAILURES['backing_up']);
        }

        if ($backup->completed_at === null) {
            return;
        }

        $destination = self::destination() ?? throw new Permanent('There is no off-site storage to archive to.');

        DB::transaction(function () use ($archive, $server, $backup, $destination): void {
            $copy = $this->copies->copyForArchive($server, $backup, $destination);

            if (! $this->move($archive, ['backing_up'], 'copying', ['copy_id' => $copy->id])) {
                $copy->delete();
            }
        });
    }

    private function awaitCopy(Archive $archive): void
    {
        $copy = $archive->copy;

        if ($copy === null || $copy->status === 'failed') {
            throw new Permanent(self::FAILURES['copying'], previous: new RuntimeException((string) $copy?->error));
        }

        if ($copy->status === 'verified') {
            $this->move($archive, ['copying'], 'checking');
        }
    }

    private function check(Archive $archive): void
    {
        $server = $this->serverOf($archive);
        $stored = $this->streamer->readBack($archive->copy, $this->beat($archive));
        [$onNode, $emptyFolders] = $this->files->contents($server, $this->beat($archive));

        if ($stored->lacks($onNode)) {
            throw new Permanent('The files changed while they were archived.');
        }

        if (! $this->fits($server, $onNode->bytes)) {
            throw new Permanent(self::TOO_BIG);
        }

        if (! $server->refresh()->isSuspended() || ! $this->panel->isOffline($server)) {
            throw new Permanent('The server was unlocked while it was archived.');
        }

        $this->deleteBackup($server, $archive);
        $this->move($archive, ['checking'], 'deleting', ['bytes' => $onNode->bytes, 'folders' => $emptyFolders]);
    }

    private function clear(Archive $archive): void
    {
        if ($this->letGo($archive)) {
            return;
        }

        if ($archive->server !== null) {
            $this->files->deleteAll($archive->server);
        }

        $this->move($archive, ['deleting'], 'archived', ['archived_at' => CarbonImmutable::now(), 'error' => null, 'cause' => null]);

        foreach (Archive::query()->where('server_uuid', $archive->server_uuid)->where('status', 'recovered')->pluck('id') as $id) {
            rescue(fn () => $this->delete(Archive::query()->with('copy.destination')->findOrFail($id)));
        }
    }

    private function undo(Archive $archive): void
    {
        $server = $archive->server;

        if ($server !== null) {
            $this->panel->unlock($server, $archive->suspended);
        }

        $this->move($archive, ['undoing'], 'failed');

        if ($server !== null) {
            rescue(fn () => $this->deleteBackup($server, $archive));
        }

        rescue(fn () => $this->copies->deleteOf($archive));

        if ($archive->refresh()->copy_id === null && ($archive->error === null || $server === null)) {
            $archive->delete();
        }
    }

    private function bringBack(Archive $archive): void
    {
        $server = $archive->server;

        if ($server === null) {
            $this->move($archive, ['recover_queued'], 'archived');

            return;
        }

        if ($this->letGo($archive)) {
            return;
        }

        if ($server->transfer !== null) {
            throw new ConflictHttpException('The server is being moved to another node.');
        }

        if (! $this->fits($server, (int) $archive->bytes)) {
            throw new ConflictHttpException(self::TOO_BIG);
        }

        if ($this->files->free($server->node) < $archive->bytes + self::SPARE_BYTES) {
            throw new ConflictHttpException('The node does not have enough free disk space right now.');
        }

        $beat = $this->beat($archive);

        foreach ($archive->folders ?? [] as $folder) {
            $this->files->createFolder($server, $folder);
            $beat();
        }

        if ($this->move($archive, ['recover_queued'], 'recovering')) {
            $this->restorer->recover($archive->copy, $server, $archive->user);
        }
    }

    private function letGo(Archive $archive): bool
    {
        return $archive->server?->isSuspended() === false
            && $this->move($archive, [$archive->status], 'recovered', ['error' => 'The server was unlocked by hand, so its files were left alone.']);
    }

    private function failed(Archive $archive, Throwable $exception): void
    {
        if (! $exception instanceof Permanent) {
            report($exception);
        }

        $status = $archive->status;
        $attempts = $archive->attempts + 1;
        $retry = $status === 'undoing'
            || (in_array($status, ['copying', 'checking', 'deleting'], true) && ! $exception instanceof Permanent && $attempts < $this->settings->attempts());
        $told = $exception instanceof Permanent || $exception instanceof ConflictHttpException;
        $cause = $told ? $exception->getPrevious()?->getMessage() : $exception->getMessage();
        $values = [
            'error' => $status === 'undoing' ? $archive->error : ($told ? $exception->getMessage() : self::FAILURES[$status]),
            'cause' => $cause !== null && $cause !== '' ? Str::limit($cause, 1000) : null,
        ];

        if ($retry) {
            Archive::query()->whereKey($archive->id)->where('status', $status)
                ->update($values + ['attempts' => $attempts, 'next_attempt_at' => Backoff::next(min(2, $attempts), CarbonImmutable::now())]);

            return;
        }

        $this->move($archive, [$status], match ($status) {
            'queued' => 'failed',
            'deleting' => 'recover_queued',
            'recover_queued', 'recovering' => 'archived',
            default => 'undoing',
        }, $values);
    }

    /**
     * @param  list<string>  $from
     * @param  array<string, mixed>  $values
     */
    private function move(Archive $archive, array $from, string $to, array $values = []): bool
    {
        $moved = Archive::query()->whereKey($archive->id)->whereIn('status', $from)->update([
            ...$values,
            ...(isset($values['folders']) ? ['folders' => json_encode($values['folders'], JSON_THROW_ON_ERROR)] : []),
            'status' => $to,
            'done_bytes' => 0,
            'attempts' => 0,
            'next_attempt_at' => null,
        ]) === 1;

        if ($moved) {
            $archive->refresh();
        }

        return $moved;
    }

    /** @return Closure(int=): void */
    private function beat(Archive $archive): Closure
    {
        $last = microtime(true);

        return static function (int $bytes = 0) use ($archive, &$last): void {
            if (microtime(true) - $last < self::BEAT_SECONDS) {
                return;
            }

            $last = microtime(true);
            $kept = Archive::query()->whereKey($archive->id)->where('status', $archive->status)->update(['heartbeat_at' => CarbonImmutable::now(), 'done_bytes' => $bytes]);

            if ($kept !== 1) {
                throw new Permanent('This was cancelled.');
            }
        };
    }

    private function serverOf(Archive $archive): Server
    {
        return $archive->server ?? throw new Permanent('The server was deleted.');
    }

    private function abandonRestores(Archive $archive): void
    {
        Restore::query()->where('copy_id', $archive->copy_id)->where('status', 'running')->each($this->restorer->abandon(...));
    }

    private function deleteBackup(Server $server, Archive $archive): void
    {
        $backup = $this->panel->archiveBackup($server, $archive->backupName());

        if ($backup !== null) {
            $this->panel->deleteBackup($backup);
        }
    }

    private function readySize(Server $server): int
    {
        if (! in_array($server->status, [null, Server::STATUS_SUSPENDED], true) || $server->transfer !== null) {
            throw new ConflictHttpException('The server is busy (installing, restoring or being moved). Try again once it is ready.');
        }

        $size = $this->files->size($server);

        if (! $this->panel->isOffline($server)) {
            throw new ConflictHttpException('Stop the server first.');
        }

        if (! $this->fits($server, $size)) {
            throw new ConflictHttpException(self::TOO_BIG);
        }

        return $size;
    }

    private function fits(Server $server, int $bytes): bool
    {
        return $server->disk === 0 || $bytes <= $server->disk * self::MIB;
    }
}
