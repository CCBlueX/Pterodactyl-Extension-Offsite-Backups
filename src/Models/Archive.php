<?php

declare(strict_types=1);

namespace OffsiteBackups\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * @property int $id
 * @property int|null $server_id
 * @property string $server_uuid
 * @property string $server_name
 * @property int|null $user_id
 * @property string $status queued|backing_up|copying|checking|deleting|undoing|archived|recover_queued|recovering|recovered|failed
 * @property bool $suspended
 * @property int|null $copy_id
 * @property int|null $bytes
 * @property list<string>|null $folders
 * @property int $done_bytes
 * @property int $attempts
 * @property \Carbon\CarbonImmutable|null $next_attempt_at
 * @property \Carbon\CarbonImmutable|null $heartbeat_at
 * @property string|null $error
 * @property string|null $cause
 * @property \Carbon\CarbonImmutable|null $archived_at
 * @property \Carbon\CarbonImmutable $created_at
 * @property \Carbon\CarbonImmutable $updated_at
 * @property Server|null $server
 * @property User|null $user
 * @property Copy|null $copy
 */
final class Archive extends Model
{
    public const array ACTIVE = ['backing_up', 'copying', 'checking', 'deleting', 'undoing', 'recovering'];

    public const array LOCKED = [...self::ACTIVE, 'archived', 'recover_queued'];

    public const array OPEN = [...self::ACTIVE, 'recover_queued', 'queued'];

    public const array CANCELLABLE = ['backing_up', 'copying', 'checking'];

    protected $table = 'ext_offsite_backups_archives';

    protected $guarded = ['id'];

    protected $attributes = ['suspended' => false, 'done_bytes' => 0, 'attempts' => 0];

    protected function casts(): array
    {
        return [
            'suspended' => 'boolean',
            'bytes' => 'integer',
            'folders' => 'array',
            'done_bytes' => 'integer',
            'attempts' => 'integer',
            'next_attempt_at' => 'immutable_datetime',
            'heartbeat_at' => 'immutable_datetime',
            'archived_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public static function locking(Server $server): ?self
    {
        return self::query()->where('server_id', $server->id)->whereIn('status', self::LOCKED)->first();
    }

    public static function refuse(Server $server, ?string $unless = null): void
    {
        $archive = self::locking($server);

        if ($archive !== null && $archive->status !== $unless) {
            throw new ConflictHttpException('This server is archived. Bring it back first.');
        }
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class)->without('allocation');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Copy, $this> */
    public function copy(): BelongsTo
    {
        return $this->belongsTo(Copy::class);
    }

    public function backupName(): string
    {
        return "Archive {$this->created_at->format('Y-m-d H:i:s')}";
    }
}
