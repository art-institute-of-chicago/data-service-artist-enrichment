<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('enrichment_runs', function (Blueprint $table) {
            $table->id();
            $table->string('command')->default('artist:enrich');
            $table->string('mode')->default('incremental');
            $table->jsonb('parameters')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->string('status')->default('running');
            $table->integer('total_artists')->default(0);
            $table->integer('processed')->default(0);
            $table->integer('matched')->default(0);
            $table->integer('no_match')->default(0);
            $table->integer('multiple_candidates')->default(0);
            $table->integer('errors')->default(0);
            $table->jsonb('summary')->nullable();
            $table->timestamps();

            $table->index('command');
            $table->index('status');
            $table->index('started_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enrichment_runs');
    }
};
