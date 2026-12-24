<?php

declare(strict_types=1);

namespace OffsiteBackups\Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use OffsiteBackups\Crypto\Vault;
use OffsiteBackups\Models\Destination;
use OffsiteBackups\Services\Archives;
use OffsiteBackups\Storage\MemoryStore;
use OffsiteBackups\Storage\Stores;
use OffsiteBackups\Transfers\Connector;
use OffsiteBackups\Transfers\Worker;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

abstract class PanelTestCase extends TestCase
{
    protected MemoryStore $store;

    protected Wings $wings;

    protected Node $node;

    protected Destination $destination;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = new MemoryStore;
        $this->app->instance(Connector::class, new readonly class($this->store) extends Connector
        {
            public function __construct(private MemoryStore $memory)
            {
                parent::__construct(new Stores, new Vault);
            }

            public function open(Destination $destination): array
            {
                return [$this->memory, null];
            }
        });

        $this->node = Node::query()->forceCreate(['name' => 'node', 'location_id' => 1, 'fqdn' => 'wings.test', 'scheme' => 'http', 'memory' => 1024, 'disk' => 102400, 'daemon_token_id' => 'token', 'daemon_token' => Crypt::encrypt(str_repeat('s', 64))]);
        $this->destination = $this->destination('dedup');
        $this->wings = new Wings($this->app);
        Http::preventStrayRequests();
        Http::fake($this->wings->answer(...));
    }

    public function createApplication(): Application
    {
        $root = sys_get_temp_dir().'/offsite-backups-tests';

        foreach (['extensions', 'cache', 'storage/framework/views', 'storage/logs'] as $folder) {
            is_dir("{$root}/{$folder}") || mkdir("{$root}/{$folder}", 0o755, true);
        }

        is_link("{$root}/extensions/offsite-backups") || symlink(dirname(__DIR__), "{$root}/extensions/offsite-backups");

        foreach ([
            'APP_ENV' => 'testing',
            'APP_KEY' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'APP_URL' => 'http://panel.test',
            'APP_CONFIG_CACHE' => "{$root}/cache/config.php",
            'APP_EVENTS_CACHE' => "{$root}/cache/events.php",
            'APP_PACKAGES_CACHE' => "{$root}/cache/packages.php",
            'APP_ROUTES_CACHE' => "{$root}/cache/routes.php",
            'APP_SERVICES_CACHE' => "{$root}/cache/services.php",
            'LARAVEL_STORAGE_PATH' => "{$root}/storage",
            'CACHE_STORE' => 'array',
            'LOG_CHANNEL' => 'null',
            'MAIL_MAILER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'SESSION_DRIVER' => 'array',
            'PTERODACTYL_EXTENSIONS_DIRECTORY' => "{$root}/extensions",
        ] as $key => $value) {
            putenv("{$key}={$value}");
            $_ENV[$key] = $_SERVER[$key] = $value;
        }

        $app = require dirname(__DIR__).'/.panel/bootstrap/app.php';
        $app->afterBootstrapping(LoadConfiguration::class, static fn (Application $app) => $app->make('config')->set([
            'database.default' => 'tests',
            'database.connections.tests' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true],
        ]));
        $app->booting(function () use ($app): void {
            $this->createTables($app->basePath('database'));
        });
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    protected function work(): void
    {
        for ($step = 0; $step < 60; $step++) {
            $advanced = $this->app->make(Archives::class)->advance();
            $copied = $this->app->make(Worker::class)->work(once: true) > 0;

            if (! $advanced && ! $copied) {
                return;
            }
        }
    }

    protected function workThroughRetries(): void
    {
        for ($hour = 0; $hour < 10; $hour++) {
            $this->work();
            $this->travel(2)->hours();
        }
    }

    protected function destination(string $format, bool $default = true): Destination
    {
        return Destination::query()->create(['name' => Str::random(8), 'kind' => 's3', 'format' => $format, 'config' => [], 'is_default' => $default]);
    }

    protected function user(bool $admin = false): User
    {
        $name = Str::lower(Str::random(8));

        return User::query()->forceCreate(['uuid' => (string) Str::uuid(), 'username' => $name, 'email' => "{$name}@example.com", 'password' => 'x', 'name_first' => 'a', 'name_last' => 'b', 'language' => 'en', 'root_admin' => $admin, 'use_totp' => false]);
    }

    /** @param array<string, mixed> $attributes */
    protected function server(User $owner, array $attributes = []): Server
    {
        $uuid = (string) Str::uuid();

        return Server::query()->forceCreate([
            'uuid' => $uuid, 'uuidShort' => mb_substr($uuid, 0, 8), 'node_id' => $this->node->id, 'name' => 'Survival', 'description' => '', 'status' => null,
            'owner_id' => $owner->id, 'memory' => 1024, 'swap' => 0, 'disk' => 0, 'io' => 500, 'cpu' => 100, 'allocation_id' => 1, 'nest_id' => 1, 'egg_id' => 1,
            'startup' => 'java', 'image' => 'java', 'database_limit' => 0, 'allocation_limit' => 0, 'backup_limit' => 0, ...$attributes,
        ]);
    }

    protected function backup(Server $server): Backup
    {
        return Backup::query()->forceCreate(['server_id' => $server->id, 'uuid' => (string) Str::uuid(), 'name' => 'Nightly', 'ignored_files' => [], 'disk' => 'wings', 'is_successful' => true, 'completed_at' => now()]);
    }

    private function createTables(string $panel): void
    {
        preg_match_all('/CREATE TABLE `(\w+)` \((.*?)\n\) ENGINE/s', (string) file_get_contents("{$panel}/schema/mysql-schema.sql"), $tables, PREG_SET_ORDER);

        foreach ($tables as [, $table, $body]) {
            Schema::create($table, static function (Blueprint $blueprint) use ($body): void {
                preg_match_all('/^\s*`(\w+)` (\w+)(.*)$/m', $body, $columns, PREG_SET_ORDER);

                foreach ($columns as [, $name, $type, $rest]) {
                    if (str_contains($rest, 'AUTO_INCREMENT')) {
                        $blueprint->id($name);

                        continue;
                    }

                    $column = str_contains($type, 'int') ? $blueprint->integer($name) : $blueprint->text($name);
                    $column->nullable();

                    if (preg_match("/DEFAULT '?([^' ,]+)/", $rest, $default) === 1 && $default[1] !== 'NULL') {
                        $column->default(str_contains(mb_strtolower($default[1]), 'current_timestamp') ? new Expression('CURRENT_TIMESTAMP') : $default[1]);
                    }
                }
            });
        }

        foreach ([...glob("{$panel}/migrations/*extension*.php"), ...glob("{$panel}/migrations/*_to_users_table.php"), ...glob(dirname(__DIR__).'/database/migrations/*.php')] as $file) {
            (require $file)->up();
        }

        DB::table('extensions')->insert(['identifier' => 'offsite-backups', 'version' => '0', 'enabled' => true]);
    }
}
