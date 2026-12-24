<?php

declare(strict_types=1);

namespace OffsiteBackups;

use Illuminate\Console\Scheduling\Schedule;
use OffsiteBackups\Console\ArchivesCommand;
use OffsiteBackups\Console\ExportCommand;
use OffsiteBackups\Console\MaintainCommand;
use OffsiteBackups\Console\TickCommand;
use OffsiteBackups\Console\WorkCommand;
use OffsiteBackups\Listeners\BackupListener;
use OffsiteBackups\Models\Archive;
use OffsiteBackups\Panel\Archived\InstallStatus;
use OffsiteBackups\Panel\Archived\Power;
use OffsiteBackups\Panel\Archived\Reinstall;
use OffsiteBackups\Panel\Archived\StateReset;
use OffsiteBackups\Panel\Archived\Suspension;
use OffsiteBackups\Panel\RestoreListener;
use OffsiteBackups\Panel\Storage\StoringCompleter;
use OffsiteBackups\Panel\Storage\StoringDeleter;
use OffsiteBackups\Panel\Storage\StoringDownloadLinks;
use OffsiteBackups\Panel\Storage\StoringInitiator;
use OffsiteBackups\Panel\Storage\StoringPresigner;
use Pterodactyl\Contracts\Backups\CompletesBackups;
use Pterodactyl\Contracts\Backups\DeletesBackups;
use Pterodactyl\Contracts\Backups\GeneratesBackupDownloadLinks;
use Pterodactyl\Contracts\Backups\InitiatesBackups;
use Pterodactyl\Contracts\Backups\PresignsBackupUploads;
use Pterodactyl\Contracts\Backups\RestoresBackupStatuses;
use Pterodactyl\Contracts\Nodes\ResetsServerStates;
use Pterodactyl\Contracts\Servers\ReinstallsServers;
use Pterodactyl\Contracts\Servers\SendsServerPower;
use Pterodactyl\Contracts\Servers\TogglesServerInstallStatus;
use Pterodactyl\Contracts\Servers\TogglesServerSuspension;
use Pterodactyl\Events\Server\OperationCompleted;
use Pterodactyl\Extensions\ExtensionProvider;
use Pterodactyl\Services\Extensions\ExtensionSettingsDefinition;

class OffsiteBackupsProvider extends ExtensionProvider
{
    public function boot(): void
    {
        $this->registerApiRoutes();
        $this->registerWebRoutes(__DIR__.'/../routes/web.php');
        $this->loadExtensionMigrations();

        $this->registerSettings(new ExtensionSettingsDefinition($this->settings(), Settings::definitions()));

        $this->wrapAction(InitiatesBackups::class, static fn (InitiatesBackups $inner): InitiatesBackups => new StoringInitiator($inner));
        $this->wrapAction(CompletesBackups::class, static fn (CompletesBackups $inner): CompletesBackups => new StoringCompleter($inner));
        $this->wrapAction(PresignsBackupUploads::class, static fn (PresignsBackupUploads $inner): PresignsBackupUploads => new StoringPresigner($inner));
        $this->wrapAction(DeletesBackups::class, static fn (DeletesBackups $inner): DeletesBackups => new StoringDeleter($inner));
        $this->wrapAction(GeneratesBackupDownloadLinks::class, static fn (GeneratesBackupDownloadLinks $inner): GeneratesBackupDownloadLinks => new StoringDownloadLinks($inner));
        $this->wrapAction(RestoresBackupStatuses::class, static fn (RestoresBackupStatuses $inner): RestoresBackupStatuses => new RestoreListener($inner));

        $this->wrapAction(SendsServerPower::class, static fn (SendsServerPower $inner): SendsServerPower => new Power($inner));
        $this->wrapAction(ReinstallsServers::class, static fn (ReinstallsServers $inner): ReinstallsServers => new Reinstall($inner));
        $this->wrapAction(TogglesServerSuspension::class, static fn (TogglesServerSuspension $inner): TogglesServerSuspension => new Suspension($inner));
        $this->wrapAction(TogglesServerInstallStatus::class, static fn (TogglesServerInstallStatus $inner): TogglesServerInstallStatus => new InstallStatus($inner));
        $this->wrapAction(ResetsServerStates::class, static fn (ResetsServerStates $inner): ResetsServerStates => new StateReset($inner));

        $this->listenToServerOperations(fn (OperationCompleted $event) => $this->app->make(BackupListener::class)->handle($event));

        $this->registerCommands([WorkCommand::class, TickCommand::class, ArchivesCommand::class, MaintainCommand::class, ExportCommand::class]);
        $this->registerSchedule(function (Schedule $schedule): void {
            $schedule->command('offsite-backups:tick')->everyMinute()->withoutOverlapping(5)->runInBackground();
            $schedule->command('offsite-backups:archives')->everyMinute()->when(static fn (): bool => Archive::query()->whereIn('status', Archive::OPEN)->exists())->runInBackground();
            $schedule->command('offsite-backups:maintain')->dailyAt('04:20')->withoutOverlapping(180)->runInBackground();

            if (! $this->app->make(Settings::class)->dedicatedWorker()) {
                $schedule->command('offsite-backups:work --max-time=3300')->everyMinute()->runInBackground();
            }
        });
    }
}
