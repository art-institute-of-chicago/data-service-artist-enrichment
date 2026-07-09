<?php

namespace App\Models;

use Aic\Hub\Foundation\AbstractModel;

class Artist extends AbstractModel
{
    public $incrementing = false;

    protected $casts = [
        'alt_titles' => 'array',
        'vocab_ids' => 'array',
        'source_updated_at' => 'datetime',
        'last_enriched_at' => 'datetime',
        'match_confidence' => 'float',
    ];

    protected $fillable = [
        'id',
        'title',
        'sort_title',
        'alt_titles',
        'birth_date',
        'death_date',
        'description',
        'source_updated_at',
        'last_enriched_at',
        'enrichment_status',
        'wikidata_id',
        'vocab_ids',
        'match_confidence',
        'match_source',
    ];

    /**
     * Artists pending enrichment (or past threshold for re-check).
     */
    public function scopeNeedsEnrichment($query, int $recheckDays = 30)
    {
        return $query->where(function ($q) use ($recheckDays) {
            $q->where('enrichment_status', 'pending')
              ->orWhereNull('last_enriched_at')
              ->orWhere('last_enriched_at', '<', now()->subDays($recheckDays));
        });
    }
}
