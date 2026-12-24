<?php

declare(strict_types=1);

namespace OffsiteBackups\Services;

use Closure;
use OffsiteBackups\Models\Copy;
use OffsiteBackups\Models\Restore;
use OffsiteBackups\Panel\Panel;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Throwable;

/**
 * Restores an off-site copy into its server: Wings downloads the archive from a single-use link.
 * Wings reports back by backup uuid, so the backup row is brought back for the report when needed.
 */
final readonly class Restorer
{
    public function __construct(private Panel $panel, private Links $links) {}

    public function restore(Copy $copy, User $user, bool $truncate): void
    {
        if ($copy->kind !== 'backup' || $copy->backup_uuid === null) {
            throw new BadRequestHttpException('Database dumps cannot be restored into a server. Download the dump instead.');
        }

        if ($copy->status !== 'verified') {
            throw new ConflictHttpException('Only finished copies can be restored.');
        }

        $server = ($copy->server_id !== null ? $this->panel->server($copy->server_id) : null) ?? throw new NotFoundHttpException('The server of this copy no longer exists.');

        if ($server->status !== null) {
            throw new ConflictHttpException('The server is busy (installing, restoring or suspended). Try again once it is ready.');
        }

        $this->start($copy, $server, $user, $truncate, fn (): string => $this->links->restoreUrl($copy));
    }

    public function recover(Copy $copy, Server $server, ?User $user): void
    {
        $this->start($copy, $server, $user, false, fn (): string => $this->links->recoverUrl($copy));
    }

    public function abandon(Restore $restore): void
    {
        $restore->update(['status' => 'failed']);

        if ($restore->revived !== null) {
            $this->panel->trashBackup($restore->backup_uuid);
        }
    }

    /** @param Closure(): string $url */
    private function start(Copy $copy, Server $server, ?User $user, bool $truncate, Closure $url): void
    {
        $status = $server->status;

        try {
            [$backup, $revived] = $this->panel->reviveBackup($server, $copy);
        } catch (Throwable $exception) {
            throw new ConflictHttpException($exception->getMessage(), $exception);
        }

        $restore = Restore::query()->create([
            'copy_id' => $copy->id,
            'server_id' => $server->id,
            'backup_uuid' => $copy->backup_uuid,
            'revived' => $revived,
            'user_id' => $user?->id,
            'truncate' => $truncate,
            'status' => 'running',
        ]);

        try {
            $link = $url();
            $this->panel->setStatus($server, $this->panel->restoringStatus());

            if ($status !== null) {
                $this->panel->sync($server);
            }

            // Wings fetches the link before it answers, so the link must already be committed here.
            $this->panel->restoreFromUrl($server, $backup, $link, $truncate);
        } catch (Throwable $exception) {
            $restore->update(['status' => 'failed']);

            if ($this->panel->isRestoring($server->refresh())) {
                $this->panel->setStatus($server, $status);
            }

            if ($status !== null) {
                rescue(fn () => $this->panel->sync($server));
            }

            $this->panel->unreviveBackup($backup, $revived);

            throw new ServiceUnavailableHttpException(null, 'Wings could not start the restore: '.$exception->getMessage(), $exception);
        }

        $this->panel->logRestore($server, $backup, $user, $truncate);
    }
}
