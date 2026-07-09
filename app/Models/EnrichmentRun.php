<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EnrichmentRun extends Model
{
    protected $casts = [
        'parameters' => 'array',
        'summary' => 'array',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    protected $fillable = [
        'command',
        'mode',
        'parameters',
        'started_at',
        'completed_at',
        'status',
        'total_artists',
        'processed',
        'matched',
        'no_match',
        'multiple_candidates',
        'errors',
        'summary',
    ];

    public function logs()
    {
        return $this->hasMany(EnrichmentLog::class);
    }

    public function incrementCounter(string $column): void
    {
        $this->increment($column);
        $this->increment('processed');
    }
}
