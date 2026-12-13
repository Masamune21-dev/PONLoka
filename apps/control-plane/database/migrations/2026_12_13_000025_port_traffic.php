<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('port_traffic', function (Blueprint $table) {
            $table->foreignUuid('olt_id')->constrained('olts')->cascadeOnDelete();
            $table->string('interface', 40);
            $table->unsignedBigInteger('sampled_at')->index();
            $table->unsignedSmallInteger('interval_seconds');
            $table->double('down_mbps')->nullable();
            $table->double('up_mbps')->nullable();
            $table->primary(['olt_id', 'interface', 'sampled_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('port_traffic');
    }
};
