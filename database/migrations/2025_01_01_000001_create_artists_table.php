<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('artists', function (Blueprint $table) {
            $table->bigInteger('id')->primary()->comment('AIC agent ID from data-aggregator');
            $table->string('title');
            $table->string('sort_title')->nullable();
            $table->jsonb('alt_titles')->nullable();
            $table->integer('birth_date')->nullable();
            $table->integer('death_date')->nullable();
            $table->text('description')->nullable();
            $table->timestamp('source_updated_at')->nullable();
            $table->timestamp('last_enriched_at')->nullable();
            $table->string('enrichment_status')->default('pending');
            $table->string('wikidata_id')->nullable()->comment('Q-ID from Wikidata');
            $table->jsonb('vocab_ids')->nullable();
            $table->decimal('match_confidence', 4, 3)->nullable();
            $table->string('match_source')->nullable();
            $table->timestamps();

            $table->index('enrichment_status');
            $table->index('source_updated_at');
            $table->index('last_enriched_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('artists');
    }
};
