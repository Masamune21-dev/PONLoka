<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nms_settings', fn (Blueprint $t) => $t->json('rx_limits')->nullable());
        Schema::table('olts', fn (Blueprint $t) => $t->unsignedSmallInteger('poll_minutes')->default(1));
        Schema::create('olt_backup_plans', function (Blueprint $t) {
            $t->foreignUuid('olt_id')->primary()->constrained('olts')->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('daily_at', 5);
            $t->unsignedSmallInteger('keep');
            $t->date('attempt_day')->nullable();
            $t->string('result')->nullable();
        });
        Schema::create('olt_backups', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('olt_id')->constrained('olts')->cascadeOnDelete();
            $t->timestamp('created_at');
            $t->longText('payload');
            $t->index(['olt_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('olt_backups');
        Schema::dropIfExists('olt_backup_plans');
        Schema::table('olts', fn (Blueprint $t) => $t->dropColumn('poll_minutes'));
        Schema::table('nms_settings', fn (Blueprint $t) => $t->dropColumn('rx_limits'));
    }
};
