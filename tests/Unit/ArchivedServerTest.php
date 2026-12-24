<?php

declare(strict_types=1);

namespace OffsiteBackups\Tests\Unit;

use Closure;
use OffsiteBackups\Models\Archive;
use OffsiteBackups\Models\Rule;
use OffsiteBackups\Models\Run;
use OffsiteBackups\Services\Archives;
use OffsiteBackups\Tests\PanelTestCase;
use Pterodactyl\Contracts\Backups\InitiatesBackups;
use Pterodactyl\Contracts\Servers\ReinstallsServers;
use Pterodactyl\Contracts\Servers\SendsServerPower;
use Pterodactyl\Contracts\Servers\TogglesServerInstallStatus;
use Pterodactyl\Contracts\Servers\TogglesServerSuspension;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Subuser;
use Pterodactyl\Models\User;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class ArchivedServerTest extends PanelTestCase
{
    private const string API = '/api/client/extensions/offsite-backups/archives';

    private User $owner;

    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = $this->user();
        $this->server = $this->server($this->owner, ['backup_limit' => 5]);
        $this->wings->files = ['world/level.dat' => 'level'];
    }

    public function test_nothing_runs_on_it_through_the_panel(): void
    {
        $this->archived();
        $this->wings->log = [];

        $this->assertRefused(fn () => $this->app->make(SendsServerPower::class)->send($this->server, 'start'));
        $this->assertRefused(fn () => $this->app->make(SendsServerPower::class)->send($this->server, 'restart'));
        $this->assertRefused(fn () => $this->app->make(ReinstallsServers::class)->reinstall($this->server));
        $this->assertRefused(fn () => $this->app->make(InitiatesBackups::class)->initiate($this->server));
        $this->assertRefused(fn () => $this->app->make(TogglesServerInstallStatus::class)->toggle($this->server));

        $this->assertSame([], $this->wings->log);
        $this->assertTrue($this->server->refresh()->isSuspended());
    }

    public function test_other_servers_are_left_alone(): void
    {
        $this->archived();
        $other = $this->server($this->owner, ['backup_limit' => 5]);

        $this->app->make(SendsServerPower::class)->send($other, 'start');
        $this->app->make(InitiatesBackups::class)->initiate($other);
        $this->app->make(TogglesServerSuspension::class)->toggle($other);

        $this->assertSame(1, $this->wings->count('POST /power'));
        $this->assertSame(1, $other->backups()->count());
        $this->assertTrue($other->refresh()->isSuspended());
    }

    public function test_scheduled_rules_skip_it(): void
    {
        $this->archived();
        $rule = Rule::query()->create(['name' => 'Nightly', 'trigger' => 'schedule', 'cron' => '0 4 * * *', 'destination_ids' => [$this->destination->id]]);
        $run = Run::query()->create(['rule_id' => $rule->id, 'server_id' => $this->server->id, 'status' => 'planned']);

        $this->artisan('offsite-backups:tick')->assertSuccessful();

        $this->assertSame(['skipped', 'The server is archived.'], [$run->refresh()->status, $run->message]);
    }

    public function test_unsuspending_does_not_open_it_and_a_suspension_waits(): void
    {
        $archive = $this->archived();
        $suspension = $this->app->make(TogglesServerSuspension::class);

        $suspension->toggle($this->server->refresh(), TogglesServerSuspension::ACTION_UNSUSPEND);
        $this->assertTrue($this->server->refresh()->isSuspended());

        $suspension->toggle($this->server, TogglesServerSuspension::ACTION_SUSPEND);
        $this->actingAs($this->owner)->postJson(self::API."/{$this->server->uuid}/recover")->assertConflict();

        $suspension->toggle($this->server, TogglesServerSuspension::ACTION_UNSUSPEND);
        $this->actingAs($this->owner)->postJson(self::API."/{$this->server->uuid}/recover")->assertNoContent();
        $this->work();

        $this->assertSame('recovered', $archive->refresh()->status);
        $this->assertNull($this->server->refresh()->status);
    }

    public function test_an_owner_archives_and_brings_back_without_an_admin(): void
    {
        $owner = $this->actingAs($this->owner);

        $owner->postJson(self::API."/{$this->server->uuid}")->assertAccepted()->assertJson(['status' => 'backing_up', 'manageable' => true, 'suspended' => false]);
        $this->work();
        $owner->getJson(self::API)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'archived')->assertJsonPath('data.0.server', $this->server->uuid);
        $owner->getJson("/api/client/servers/{$this->server->uuid}/files/list")->assertConflict();

        $owner->postJson(self::API."/{$this->server->uuid}/recover")->assertNoContent();
        $owner->getJson(self::API)->assertJsonPath('data.0.status', 'recovered');
        $this->assertSame(['world/level.dat' => 'level'], $this->wings->files);

        $owner->postJson(self::API."/{$this->server->uuid}")->assertAccepted();
        $owner->deleteJson(self::API."/{$this->server->uuid}")->assertNoContent();
        $this->work();
        $owner->getJson(self::API)->assertJsonPath('data.0.status', 'recovered');
    }

    public function test_only_the_owner_and_admins_may(): void
    {
        $this->archived();
        $subuser = $this->user();
        Subuser::query()->forceCreate(['user_id' => $subuser->id, 'server_id' => $this->server->id, 'permissions' => ['control.start', 'backup.restore']]);

        $this->actingAs($subuser)->getJson(self::API)->assertOk()->assertJsonPath('data.0.manageable', false);
        $this->actingAs($subuser)->postJson(self::API."/{$this->server->uuid}/recover")->assertNotFound();

        $stranger = $this->user();
        $this->actingAs($stranger)->getJson(self::API)->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($stranger)->postJson(self::API."/{$this->server->uuid}/recover")->assertNotFound();
        $this->actingAs($stranger)->getJson('/api/admin/extensions/offsite-backups/archives')->assertForbidden();

        $this->actingAs($this->user(admin: true))->postJson(self::API."/{$this->server->uuid}/recover")->assertNoContent();
    }

    public function test_admins_get_the_offline_servers_with_the_biggest_first(): void
    {
        $this->archived();
        $idle = $this->server($this->owner, ['name' => 'Idle']);
        $this->server($this->owner, ['name' => 'Installing', 'status' => 'installing']);
        $this->wings->files = ['world' => str_repeat('x', 300), 'logs' => ''];
        $admin = $this->actingAs($this->user(admin: true));

        $admin->getJson('/api/admin/extensions/offsite-backups/archives/candidates')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $idle->id)
            ->assertJsonPath('data.0.owner', $this->owner->username)
            ->assertJsonPath('data.0.bytes', 300)
            ->assertJsonPath('data.0.last_activity', null)
            ->assertJsonPath('data.0.last_run', '2023-11-14T22:13:20+00:00');

        $this->app->make(SendsServerPower::class)->send($idle, 'start');
        $started = now()->subHour()->toAtomString();
        $response = $admin->getJson('/api/admin/extensions/offsite-backups/archives/candidates');
        $this->assertGreaterThan($started, $response->json('data.0.last_run'));
        $this->assertGreaterThan($started, $response->json('data.0.last_activity'));

        $admin->postJson('/api/admin/extensions/offsite-backups/archives', ['server_id' => $idle->id])->assertAccepted()->assertJsonPath('status', 'backing_up');
        $admin->getJson('/api/admin/extensions/offsite-backups/archives/candidates')->assertJsonCount(0, 'data');
    }

    private function archived(): Archive
    {
        $archive = $this->app->make(Archives::class)->archive($this->server, $this->owner);
        $this->work();
        $this->assertSame('archived', $archive->refresh()->status, (string) $archive->cause);
        $this->server->refresh();

        return $archive;
    }

    private function assertRefused(Closure $action): void
    {
        try {
            $action();
        } catch (ConflictHttpException $exception) {
            $this->assertSame('This server is archived. Bring it back first.', $exception->getMessage());

            return;
        }

        $this->fail('An archived server accepted that.');
    }
}
