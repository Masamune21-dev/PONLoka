<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('olt_cli_endpoints', function (Blueprint $t) {
            $t->foreignUuid('site_id')->constrained();
            $t->string('ip', 45);
            $t->string('transport', 8);
            $t->unsignedInteger('port');
            $t->primary(['site_id', 'ip', 'transport', 'port']);
        });
        Schema::create('olt_access_profiles', function (Blueprint $t) {
            $t->foreignUuid('olt_id')->primary()->references('olt_id')->on('olt_connections')->cascadeOnDelete();
            $t->text('write_secret')->nullable();
            $t->string('cli_transport', 8)->nullable();
            $t->unsignedInteger('cli_port')->nullable();
            $t->text('cli_secret')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('olt_access_profiles');
        Schema::dropIfExists('olt_cli_endpoints');
    }
};
