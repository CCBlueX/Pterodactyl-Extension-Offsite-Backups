<?php

declare(strict_types=1);

namespace OffsiteBackups\Http\Presenters;

use OffsiteBackups\Models\Archive;
use Pterodactyl\Models\User;

final readonly class ArchivePresenter
{
    public const array WITH = ['copy.destination', 'server', 'user'];

    /** @return array<string, mixed> */
    public static function forUser(Archive $archive, User $user): array
    {
        return [
            'server' => $archive->server_uuid,
            'status' => $archive->status,
            'suspended' => $archive->suspended,
            'manageable' => $user->root_admin || ($archive->server?->owner_id === $user->id && ! $archive->suspended),
            'progress' => self::progress($archive),
            'bytes' => $archive->bytes,
            'archived_at' => CopyPresenter::date($archive->archived_at),
            'error' => $archive->error,
        ];
    }

    /** @return array<string, mixed> */
    public static function forAdmin(Archive $archive): array
    {
        return [
            'id' => $archive->id,
            'server' => ['id' => $archive->server_id, 'uuid' => $archive->server_uuid, 'name' => $archive->server->name ?? $archive->server_name],
            'status' => $archive->status,
            'suspended' => $archive->suspended,
            'requested_by' => $archive->user?->username,
            'progress' => self::progress($archive),
            'bytes' => $archive->bytes,
            'stored_bytes' => $archive->copy?->stored_bytes,
            'copy_id' => $archive->copy?->status === 'verified' ? $archive->copy_id : null,
            'destination' => $archive->copy?->destination->name,
            'archived_at' => CopyPresenter::date($archive->archived_at),
            'created_at' => CopyPresenter::date($archive->created_at),
            'error' => $archive->error ?? $archive->copy?->error,
            'cause' => $archive->cause,
        ];
    }

    /** @return array{done: int, total: int}|null */
    private static function progress(Archive $archive): ?array
    {
        $total = (int) $archive->copy?->source_bytes;

        return match ($archive->status) {
            'copying' => ['done' => (int) $archive->copy?->done_bytes, 'total' => $total],
            'checking', 'recovering' => ['done' => min($archive->done_bytes, $total), 'total' => $total],
            default => null,
        };
    }
}
