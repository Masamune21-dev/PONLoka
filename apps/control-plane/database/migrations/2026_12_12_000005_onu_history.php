<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('onu_samples', function (Blueprint $t) {
            $t->foreignUuid('binding_id')->constrained();
            $t->bigInteger('version');
            $t->bigInteger('sample_time')->index();
            $t->integer('rx_milli')->nullable();
            $t->primary(['binding_id', 'version']);
            $t->index(['binding_id', 'sample_time']);
        });
        Schema::create('onu_rollups', function (Blueprint $t) {
            $t->foreignUuid('binding_id')->constrained();
            $t->integer('period');
            $t->bigInteger('bucket');
            $t->bigInteger('samples');
            $t->bigInteger('valid');
            $t->bigInteger('sum_milli');
            $t->integer('min_milli')->nullable();
            $t->integer('max_milli')->nullable();
            $t->primary(['binding_id', 'period', 'bucket']);
            $t->index(['period', 'bucket']);
        });
        Schema::create('onu_events', function (Blueprint $t) {
            $t->foreignUuid('binding_id')->constrained();
            $t->bigInteger('version');
            $t->bigInteger('sample_time')->index();
            $t->string('previous', 24);
            $t->string('current_state', 24);
            $t->primary(['binding_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('onu_events');
        Schema::dropIfExists('onu_rollups');
        Schema::dropIfExists('onu_samples');
    }
};
