<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const ADMIN = ['users.manage', 'settings.manage', 'audit.read', 'reports.read'];

    public function up(): void
    {
        Schema::create('nms_settings', function (Blueprint $t) {
            $t->foreignUuid('tenant_id')->primary()->constrained('tenants');
            $t->integer('refresh_seconds')->default(30);
            $t->integer('confirmations')->default(2);
            $t->text('token')->nullable();
            $t->string('chat')->nullable();
            $t->boolean('telegram')->default(false);
            $t->boolean('recovery')->default(true);
        });
        Schema::create('nms_roles', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('tenant_id')->constrained('tenants');
            $t->string('name');
            $t->json('abilities');
            $t->unique(['tenant_id', 'name']);
        });
        Schema::create('nms_members', function (Blueprint $t) {
            $t->foreignId('user_id')->primary()->constrained('users');
            $t->foreignUuid('tenant_id')->constrained('tenants');
            $t->foreignId('role_id')->constrained('nms_roles');
            $t->boolean('enabled');
            $t->json('sites');
        });
        Schema::create('nms_audit', function (Blueprint $t) {
            $t->id();
            $t->uuid('tenant_id');
            $t->string('actor');
            $t->string('action');
            $t->string('target')->nullable();
            $t->integer('status');
            $t->timestamp('created_at');
            $t->index(['tenant_id', 'id']);
        });
        Schema::create('telegram_queue', function (Blueprint $t) {
            $t->id();
            $t->uuid('tenant_id');
            $t->uuid('alarm_id');
            $t->string('event');
            $t->integer('attempts')->default(0);
            $t->timestamp('available_at');
            $t->unique(['alarm_id', 'event']);
        });
        // Bootstrap only the single existing full operator of a deployment.
        foreach (DB::table('tenants')->pluck('id') as $tenant) {
            $sites = DB::table('sites')->where('tenant_id', $tenant)->pluck('id');
            $owners = DB::table('site_grants')->whereIn('site_id', $sites)->whereIn('ability', ['inventory.read', 'inventory.manage', 'olt.connection.manage', 'alarm.assign', 'alarm.silence', 'alarm.ack', 'onu.label'])->groupBy('user_id')->havingRaw('count(*) = ?', [$sites->count() * 7])->pluck('user_id');
            if ($owners->count() === 1) {
                foreach ($sites as $site) {
                    foreach (self::ADMIN as $ability) {
                        DB::table('site_grants')->insert(['user_id' => $owners->first(), 'site_id' => $site, 'ability' => $ability]);
                    }
                }
            }
        }
    }

    public function down(): void
    {
        DB::table('site_grants')->whereIn('ability', self::ADMIN)->delete();
        foreach (['telegram_queue', 'nms_audit', 'nms_members', 'nms_roles', 'nms_settings'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
