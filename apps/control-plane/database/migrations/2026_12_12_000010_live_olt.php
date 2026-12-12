<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('olt_endpoints', function (Blueprint $t) {
            $t->foreignUuid('site_id')->constrained();
            $t->string('ip', 45);
            $t->unsignedInteger('port');
            $t->primary(['site_id', 'ip', 'port']);
        });
        Schema::create('olt_connections', function (Blueprint $t) {
            $t->foreignUuid('olt_id')->primary()->constrained();
            $t->string('ip', 45);
            $t->unsignedInteger('port');
            $t->unique(['ip', 'port']);
            $t->text('secret');
            $t->boolean('paused')->default(false);
            $t->timestampTz('last_attempt_at')->nullable();
            $t->string('error')->nullable();
            $t->string('sys_name')->nullable();
            $t->string('sys_object_id')->nullable();
            $t->string('sys_descr', 500)->nullable();
            $t->string('uptime')->nullable();
        });
        Schema::table('pon_ports', function (Blueprint $t) {
            $t->string('link_state', 16)->nullable();
            $t->timestampTz('link_observed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pon_ports', fn (Blueprint $t) => $t->dropColumn(['link_state', 'link_observed_at']));
        Schema::dropIfExists('olt_connections');
        Schema::dropIfExists('olt_endpoints');
    }
};
