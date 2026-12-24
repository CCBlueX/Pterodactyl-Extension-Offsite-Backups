<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ext_offsite_backups_archives', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('server_id')->nullable();
            $table->char('server_uuid', 36);
            $table->string('server_name', 191);
            $table->unsignedInteger('user_id')->nullable();
            $table->string('status', 16)->default('queued');
            $table->boolean('suspended')->default(false);
            $table->unsignedBigInteger('copy_id')->nullable()->unique();
            $table->unsignedBigInteger('bytes')->nullable();
            $table->longText('folders')->nullable();
            $table->unsignedBigInteger('done_bytes')->default(0);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('heartbeat_at')->nullable();
            $table->text('error')->nullable();
            $table->text('cause')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();

            $table->index(['server_uuid', 'status']);
            $table->index('status');
            $table->foreign('server_id')->references('id')->on('servers')->nullOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('copy_id')->references('id')->on('ext_offsite_backups_copies')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_offsite_backups_archives');
    }
};
