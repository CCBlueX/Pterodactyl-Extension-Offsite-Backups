<?php

declare(strict_types=1);

namespace OffsiteBackups\Tests\Unit;

use OffsiteBackups\Models\Archive;
use OffsiteBackups\Models\Copy;
use OffsiteBackups\Models\Rule;
use OffsiteBackups\Models\ServerSetting;
use OffsiteBackups\Services\Archives;
use OffsiteBackups\Services\Copies;
use OffsiteBackups\Services\Retention;
use OffsiteBackups\Tests\PanelTestCase;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

final class ArchiveKeepingTest extends PanelTestCase
{
    private const array FILES = ['world/level.dat' => 'level'];

    private User $owner;

    private Server $server;

    private Archive $archive;

    private Rule $rule;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = $this->user();
        $this->server = $this->server($this->owner);
        $this->wings->files = self::FILES;
        $this->archive = $this->app->make(Archives::class)->archive($this->server, $this->owner);
        $this->work();
        $this->assertSame('archived', $this->archive->refresh()->status);
        $this->rule = Rule::query()->create(['name' => 'Every backup', 'trigger' => 'backup', 'destination_ids' => [$this->destination->id], 'keep_newest' => 1, 'max_age_days' => 1]);
    }

    public function test_retention_keeps_it_however_old_it_gets(): void
    {
        $this->travel(400)->days();
        $copies = [$this->copy(), $this->copy(), $this->copy()];

        foreach ($copies as $copy) {
            $this->app->make(Retention::class)->afterCopy($copy);
        }

        $this->travel(400)->days();
        $this->artisan('offsite-backups:maintain')->assertSuccessful();

        $this->assertModelMissing($copies[0]);
        $this->assertModelExists($copies[2]);
        $this->assertRecoverable();
    }

    public function test_quotas_neither_delete_nor_count_it(): void
    {
        ServerSetting::query()->create(['server_id' => $this->server->id, 'max_copies' => 1, 'max_storage_gb' => 1]);
        $this->archive->copy->update(['stored_bytes' => 5 * 1024 ** 3]);
        $old = $this->copy();
        $new = $this->copy();

        $this->app->make(Retention::class)->afterCopy($new);

        $this->assertModelMissing($old);
        $this->assertModelExists($new);
        $this->assertRecoverable();
    }

    public function test_it_outlives_its_server_until_an_admin_deletes_it(): void
    {
        $ordinary = $this->copy();
        $this->server->delete();
        $this->artisan('offsite-backups:maintain');
        $this->travel(400)->days();
        $this->artisan('offsite-backups:maintain');

        $this->assertModelMissing($ordinary);
        $this->assertNull($this->archive->refresh()->server_id);
        $this->assertModelExists($this->archive->copy);

        $admin = $this->actingAs($this->user(admin: true));
        $admin->getJson('/api/admin/extensions/offsite-backups/archives')->assertOk()->assertJsonPath('data.0.server.id', null)->assertJsonPath('data.0.copy_id', $this->archive->copy_id);
        $admin->deleteJson("/api/admin/extensions/offsite-backups/archives/{$this->archive->id}")->assertNoContent();

        $this->assertModelMissing($this->archive);
        $this->assertSame(0, Copy::query()->count());
        $this->assertSame([], array_filter(array_keys($this->store->objects), static fn (string $path): bool => str_contains($path, 'manifests')));
    }

    public function test_admins_cannot_delete_it_by_accident(): void
    {
        $admin = $this->actingAs($this->user(admin: true));
        $api = '/api/admin/extensions/offsite-backups';

        $admin->deleteJson("{$api}/copies/{$this->archive->copy_id}")->assertConflict();
        $admin->postJson("{$api}/copies/bulk", ['action' => 'delete', 'ids' => [$this->archive->copy_id]])->assertOk()->assertJson(['done' => 0, 'failed' => 1]);
        $admin->deleteJson("{$api}/destinations/{$this->destination->id}", ['with_copies' => true])->assertConflict();
        $admin->deleteJson("{$api}/archives/{$this->archive->id}")->assertConflict();

        $this->assertRecoverable();
    }

    public function test_pruning_keeps_the_data_it_needs(): void
    {
        $other = $this->copy();
        $this->app->make(Copies::class)->delete($other);
        $this->travel(3)->days();
        $this->artisan('offsite-backups:maintain');

        $this->assertRecoverable();
    }

    public function test_a_check_that_fails_leaves_it_recoverable(): void
    {
        $objects = $this->store->objects;
        $this->store->objects = [];
        $copy = $this->archive->copy->load('destination');

        $this->assertFalse($this->app->make(Copies::class)->check($copy));
        $this->assertSame('verified', $copy->refresh()->status);
        $this->assertNotNull($copy->error);

        $this->store->objects = $objects;
        $this->assertRecoverable();
    }

    private function copy(): Copy
    {
        $backup = $this->backup($this->server);

        return Copy::query()->create([
            'uuid' => $backup->uuid, 'server_id' => $this->server->id, 'server_uuid' => $this->server->uuid, 'server_name' => 'Survival', 'backup_uuid' => $backup->uuid,
            'backup_name' => 'Nightly', 'destination_id' => $this->destination->id, 'rule_id' => $this->rule->id, 'status' => 'verified', 'stored_bytes' => 100,
        ])->refresh();
    }

    private function assertRecoverable(): void
    {
        $this->app->make(Archives::class)->recover($this->archive->refresh(), $this->owner);
        $this->work();

        $this->assertSame('recovered', $this->archive->refresh()->status, (string) $this->archive->cause);
        $this->assertSame(self::FILES, $this->wings->files);
    }
}
