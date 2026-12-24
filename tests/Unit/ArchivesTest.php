<?php

declare(strict_types=1);

namespace OffsiteBackups\Tests\Unit;

use Illuminate\Support\Str;
use OffsiteBackups\Models\Archive;
use OffsiteBackups\Models\Copy;
use OffsiteBackups\Models\ServerSetting;
use OffsiteBackups\Services\Archives;
use OffsiteBackups\Tests\PanelTestCase;
use OffsiteBackups\Transfers\Worker;
use PHPUnit\Framework\Attributes\DataProvider;
use Pterodactyl\Contracts\Nodes\ResetsServerStates;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class ArchivesTest extends PanelTestCase
{
    private const array FILES = [
        '.pteroignore' => "logs\nworld",
        '.env' => 'SECRET=1',
        'world/level.dat' => 'level',
        'world/region/r.0.0.mca' => 'region data',
        'logs/latest.log' => '',
        'plugins/.cache/state' => 'cached',
        'current' => ['link' => 'world/level.dat'],
        'outside' => ['link' => '/mnt/shared'],
        'backups' => null,
        'cache/a/b' => null,
    ];

    private User $owner;

    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = $this->user();
        $this->server = $this->server($this->owner);
        $this->wings->files = self::FILES;
    }

    /** @return array<string, array{0: string, 1: int, 2: string}> */
    public static function failures(): array
    {
        return [
            'lock' => ['POST /sync', 1, 'The node could not back up the server.'],
            'backup' => ['POST /backup', 1, 'The node could not back up the server.'],
            'download' => ['GET /download/backup', 99, 'The backup could not be copied off-site.'],
            'listing' => ['GET /files/list-directory', 99, 'The off-site copy could not be checked.'],
            'backup removal' => ['DELETE /backup/*', 99, 'The off-site copy could not be checked.'],
            'file removal' => ['POST /files/delete', 99, 'The files could not be removed from the node.'],
        ];
    }

    /** @return array<string, array{0: string}> */
    public static function formats(): array
    {
        return ['deduplicated' => ['dedup'], 'plain' => ['archive']];
    }

    #[DataProvider('formats')]
    public function test_an_archived_server_comes_back_with_every_file(string $format): void
    {
        $this->destination->update(['format' => $format]);

        $archive = $this->archived();

        $this->assertSame([], $this->wings->files);
        $this->assertSame([], $this->wings->backups);
        $this->assertSame(0, Backup::query()->count());
        $this->assertTrue($this->server->refresh()->isSuspended());
        $this->assertTrue($this->wings->suspended);
        $this->assertSame('verified', $archive->copy->status);

        $this->archives()->recover($archive, $this->owner);
        $this->work();

        $this->assertEquals(self::FILES, $this->wings->files);
        $this->assertNull($this->server->refresh()->status);
        $this->assertFalse($this->wings->suspended);
        $this->assertSame('recovered', $archive->refresh()->status);
        $this->assertSame('verified', $archive->copy->status);
    }

    public function test_the_previous_archive_stays_until_the_new_one_was_checked(): void
    {
        $first = $this->archived();
        $this->archives()->recover($first, $this->owner);
        $this->work();
        $this->wings->files['world/level.dat'] = 'played on';
        $this->wings->before = function (string $request) use ($first): void {
            if ($request === 'POST /files/delete') {
                $this->assertSame(2, Copy::query()->where('status', 'verified')->count());
                $this->assertModelExists($first);
            }
        };

        $second = $this->archived();

        $this->assertModelMissing($first);
        $this->assertSame([$second->copy_id], Copy::query()->pluck('id')->all());

        $this->archives()->recover($second, $this->owner);
        $this->work();

        $this->assertSame('played on', $this->wings->files['world/level.dat']);
    }

    public function test_a_failed_new_archive_keeps_the_previous_one(): void
    {
        $first = $this->archived();
        $this->archives()->recover($first, $this->owner);
        $this->work();
        $this->wings->failures['GET /download/backup'] = 99;

        $this->archives()->archive($this->server->refresh(), $this->owner);
        $this->workThroughRetries();

        $this->assertSame(['recovered', 'failed'], Archive::query()->orderBy('id')->pluck('status')->all());
        $this->assertSame([$first->copy_id], Copy::query()->pluck('id')->all());
        $this->assertEquals(self::FILES, $this->wings->files);
    }

    #[DataProvider('failures')]
    public function test_a_failure_leaves_the_server_as_it_was(string $request, int $times, string $error): void
    {
        $this->wings->failures[$request] = $times;

        $archive = $this->archives()->archive($this->server, $this->owner);
        $this->workThroughRetries();

        $this->assertEquals(self::FILES, $this->wings->files);
        $this->assertNull($this->server->refresh()->status);
        $this->assertFalse($this->wings->suspended);
        $this->assertSame($error, $archive->refresh()->error);
        $this->assertContains($archive->status, ['failed', 'recovered']);
        $this->assertNull(Archive::locking($this->server));
    }

    public function test_no_file_is_deleted_when_the_copy_reads_back_damaged(): void
    {
        $this->wings->before = function (string $request): void {
            if ($request === 'GET /files/list-directory') {
                $this->fail('The node was looked at although the copy is damaged.');
            }
        };
        $archive = $this->copiedOffSite();

        foreach ($this->store->objects as $path => $object) {
            if (str_contains($path, '/packs/')) {
                $this->store->objects[$path]['body'] = strrev($object['body']);
            }
        }

        $this->workThroughRetries();

        $this->assertSame(0, $this->wings->count('POST /files/delete'));
        $this->assertEquals(self::FILES, $this->wings->files);
        $this->assertNull($this->server->refresh()->status);
        $this->assertSame('failed', $archive->refresh()->status);
        $this->assertSame(0, Copy::query()->count());
        $this->assertSame([], $this->wings->backups);
    }

    public function test_no_file_is_deleted_when_the_copy_is_another_archive(): void
    {
        $this->destination->update(['format' => 'archive']);
        $archive = $this->copiedOffSite();
        $path = (string) $archive->copy->path;
        $this->store->objects[$path]['body'] = (string) gzencode(str_replace('region data', 'other bytes', (string) gzdecode($this->store->objects[$path]['body'])));

        $this->work();

        $this->assertSame('The copy does not match the backup it was made from.', $archive->refresh()->error);
        $this->assertSame(0, $this->wings->count('POST /files/delete'));
        $this->assertEquals(self::FILES, $this->wings->files);
        $this->assertNull($this->server->refresh()->status);
    }

    public function test_files_that_changed_since_the_backup_are_kept(): void
    {
        $this->wings->before = function (string $request): void {
            if ($request === 'GET /download/backup') {
                $this->wings->files['late.txt'] = 'uploaded meanwhile';
            }
        };

        $archive = $this->archives()->archive($this->server, $this->owner);
        $this->work();

        $this->assertSame('The files changed while they were archived.', $archive->refresh()->error);
        $this->assertEquals(self::FILES + ['late.txt' => 'uploaded meanwhile'], $this->wings->files);
        $this->assertNull($this->server->refresh()->status);
    }

    public function test_files_edited_since_the_backup_are_kept(): void
    {
        $this->wings->before = function (string $request): void {
            if ($request === 'GET /download/backup') {
                $this->wings->modified += 60;
            }
        };

        $archive = $this->archives()->archive($this->server, $this->owner);
        $this->work();

        $this->assertSame('The files changed while they were archived.', $archive->refresh()->error);
        $this->assertSame(0, $this->wings->count('POST /files/delete'));
    }

    public function test_files_wings_hides_do_not_get_in_the_way(): void
    {
        $this->wings->hidden = ['.env'];

        $this->assertSame('archived', $this->archived()->status);
    }

    public function test_a_server_unlocked_meanwhile_keeps_its_files(): void
    {
        $this->wings->before = function (string $request): void {
            if ($request === 'GET /download/backup') {
                Server::query()->whereKey($this->server->id)->update(['status' => null]);
            }
        };

        $archive = $this->archives()->archive($this->server, $this->owner);
        $this->work();

        $this->assertSame('The server was unlocked while it was archived.', $archive->refresh()->error);
        $this->assertEquals(self::FILES, $this->wings->files);
    }

    public function test_files_of_a_server_unlocked_by_hand_are_left_alone(): void
    {
        $archive = $this->archived();
        $this->server->refresh()->update(['status' => null]);
        $this->wings->files = ['new.txt' => 'started over'];

        $this->archives()->recover($archive, $this->owner);
        $this->work();

        $this->assertSame('recovered', $archive->refresh()->status);
        $this->assertSame(['new.txt' => 'started over'], $this->wings->files);
        $this->assertSame('verified', $archive->copy->status);

        $archive->update(['status' => 'deleting']);
        $this->work();

        $this->assertSame(['new.txt' => 'started over'], $this->wings->files);
    }

    public function test_a_backup_of_the_same_name_is_not_touched(): void
    {
        $archive = $this->archives()->archive($this->server, $this->owner);
        $own = $this->backup($this->server);
        $own->update(['name' => $archive->backupName()]);
        $this->work();

        $this->assertSame('archived', $archive->refresh()->status);
        $this->assertModelExists($own);
        $this->assertFalse($own->refresh()->trashed());
    }

    public function test_cancelling_puts_everything_back(): void
    {
        $archive = $this->archives()->archive($this->server, $this->owner);
        $this->archives()->advance();
        $this->archives()->advance();
        $this->assertSame('copying', $archive->refresh()->status);

        $this->archives()->cancel($archive);
        $this->work();

        $this->assertModelMissing($archive);
        $this->assertSame(0, Copy::query()->count());
        $this->assertSame([], $this->wings->backups);
        $this->assertEquals(self::FILES, $this->wings->files);
        $this->assertNull($this->server->refresh()->status);
    }

    public function test_an_archived_server_cannot_be_cancelled(): void
    {
        $this->expectException(ConflictHttpException::class);
        $this->archives()->cancel($this->archived());
    }

    public function test_a_node_works_on_one_server_at_a_time_and_brings_back_first(): void
    {
        $archived = $this->archived();
        $this->wings->completesBackups = false;
        $second = $this->archives()->archive($this->server($this->owner), $this->owner);
        $third = $this->archives()->archive($this->server($this->owner), $this->owner);
        $this->work();

        $this->assertSame(['backing_up', 'queued'], [$second->refresh()->status, $third->refresh()->status]);

        $this->archives()->recover($archived, $this->owner);
        $this->work();
        $this->assertSame('recover_queued', $archived->refresh()->status);

        $this->archives()->cancel($second);
        $this->work();
        $this->assertSame(['recovered', 'backing_up'], [$archived->refresh()->status, $third->refresh()->status]);
    }

    public function test_only_the_node_that_brings_a_server_back_makes_others_wait(): void
    {
        $archived = $this->archived();
        $this->wings->reportsRestores = false;
        $this->archives()->recover($archived, $this->owner);
        $this->work();
        $elsewhere = $this->node->replicate()->forceFill(['name' => 'elsewhere', 'uuid' => (string) Str::uuid(), 'disk' => 51200]);
        $elsewhere->save();
        $same = $this->archives()->archive($this->server($this->owner), $this->owner);
        $other = $this->archives()->archive($this->server($this->owner, ['node_id' => $elsewhere->id]), $this->owner);

        $this->work();

        $this->assertSame(['recovering', 'queued', 'archived'], [$archived->refresh()->status, $same->refresh()->status, $other->refresh()->status]);
    }

    public function test_only_a_stopped_server_with_room_to_come_back_is_archived(): void
    {
        $refused = function (Server $server, User $user): string {
            try {
                $this->archives()->archive($server, $user);
            } catch (ConflictHttpException $exception) {
                return $exception->getMessage();
            }

            return 'accepted';
        };

        $this->wings->state = 'running';
        $this->assertSame('Stop the server first.', $refused($this->server, $this->owner));

        $this->wings->state = 'offline';
        $this->wings->files['big'] = str_repeat('x', 2 * 1024 * 1024);
        $this->assertStringContainsString('disk limit', $refused($this->server($this->owner, ['disk' => 1]), $this->owner));
        $this->assertStringContainsString('busy', $refused($this->server($this->owner, ['status' => 'installing']), $this->owner));
        $this->assertSame('This server is suspended.', $refused($this->server($this->owner, ['status' => 'suspended']), $this->owner));

        ServerSetting::query()->create(['server_id' => $this->server->id, 'enabled' => false]);
        $this->assertStringContainsString('turned off', $refused($this->server, $this->owner));
        $this->assertSame('accepted', $refused($this->server, $this->user(admin: true)));
        $this->assertStringContainsString('already', $refused($this->server, $this->user(admin: true)));
    }

    public function test_a_full_node_changes_nothing(): void
    {
        $this->node->update(['disk' => 512]);

        $archive = $this->archives()->archive($this->server, $this->owner);
        $this->work();

        $this->assertSame('failed', $archive->refresh()->status);
        $this->assertStringContainsString('free disk space', $archive->error);
        $this->assertSame(0, $this->wings->count('POST /sync'));
    }

    public function test_a_server_stays_archived_while_the_node_is_full(): void
    {
        $archive = $this->archived();
        $this->node->update(['disk' => 512]);

        $this->archives()->recover($archive, $this->owner);
        $this->work();

        $this->assertSame('archived', $archive->refresh()->status);
        $this->assertStringContainsString('free disk space', $archive->error);
        $this->assertTrue($this->server->refresh()->isSuspended());
    }

    public function test_a_suspended_server_stays_suspended(): void
    {
        $this->server->update(['status' => 'suspended']);
        $admin = $this->user(admin: true);
        $archive = $this->archived($admin);

        try {
            $this->archives()->recover($archive, $this->owner);
            $this->fail('The owner brought back a suspended server.');
        } catch (ConflictHttpException) {
        }

        $this->archives()->recover($archive, $admin);
        $this->work();

        $this->assertSame('recovered', $archive->refresh()->status);
        $this->assertEquals(self::FILES, $this->wings->files);
        $this->assertTrue($this->server->refresh()->isSuspended());
        $this->assertTrue($this->wings->suspended);
    }

    public function test_a_node_restart_locks_a_half_restored_server_again(): void
    {
        $archive = $this->archived();
        $this->wings->reportsRestores = false;
        $this->archives()->recover($archive, $this->owner);
        $this->work();
        $this->assertSame('recovering', $archive->refresh()->status);

        $this->app->make(ResetsServerStates::class)->reset($this->node);

        $this->assertSame('archived', $archive->refresh()->status);
        $this->assertTrue($this->server->refresh()->isSuspended());

        $this->wings->reportsRestores = true;
        $this->archives()->recover($archive, $this->owner);
        $this->work();

        $this->assertEquals(self::FILES, $this->wings->files);
        $this->assertNull($this->server->refresh()->status);
    }

    public function test_the_command_does_all_of_it(): void
    {
        $archive = $this->archives()->archive($this->server, $this->owner);
        $this->artisan('offsite-backups:archives')->assertSuccessful();

        $this->assertSame('archived', $archive->refresh()->status);
        $this->assertSame([], $this->wings->files);
    }

    public function test_a_node_restart_during_the_backup_unlocks_the_server(): void
    {
        $this->wings->completesBackups = false;
        $archive = $this->archives()->archive($this->server, $this->owner);
        $this->work();
        $this->assertSame('backing_up', $archive->refresh()->status);

        $this->app->make(ResetsServerStates::class)->reset($this->node);
        $this->work();

        $this->assertSame('failed', $archive->refresh()->status);
        $this->assertNull($this->server->refresh()->status);
        $this->assertSame(0, Backup::query()->count());
    }

    public function test_a_restore_wings_refuses_leaves_the_server_locked(): void
    {
        $archive = $this->archived();
        $this->wings->failures['POST /backup/*/restore'] = 1;

        $this->archives()->recover($archive, $this->owner);
        $this->work();

        $this->assertSame('archived', $archive->refresh()->status);
        $this->assertTrue($this->server->refresh()->isSuspended());
        $this->assertTrue($this->wings->suspended);
        $this->assertSame(0, Backup::query()->count());
    }

    public function test_a_restore_wings_never_reports_can_be_tried_again(): void
    {
        $archive = $this->archived();
        $this->wings->reportsRestores = false;
        $this->archives()->recover($archive, $this->owner);
        $this->work();
        $this->travel(14)->minutes();
        $this->work();
        $this->assertSame('recovering', $archive->refresh()->status);

        $this->travel(2)->minutes();
        $this->work();

        $this->assertSame('archived', $archive->refresh()->status);
        $this->assertTrue($this->server->refresh()->isSuspended());
        $this->assertTrue($this->wings->suspended);
        $this->assertSame(0, Backup::query()->count());
    }

    private function archives(): Archives
    {
        return $this->app->make(Archives::class);
    }

    private function copiedOffSite(): Archive
    {
        $archive = $this->archives()->archive($this->server, $this->owner);

        for ($step = 0; $step < 5 && $archive->refresh()->status !== 'checking'; $step++) {
            $this->archives()->advance();
            $this->app->make(Worker::class)->work(once: true);
        }

        $this->assertSame('checking', $archive->status);

        return $archive;
    }

    private function archived(?User $user = null): Archive
    {
        $archive = $this->archives()->archive($this->server->refresh(), $user ?? $this->owner);
        $this->work();
        $this->assertSame('archived', $archive->refresh()->status, (string) $archive->cause);

        return $archive;
    }
}
