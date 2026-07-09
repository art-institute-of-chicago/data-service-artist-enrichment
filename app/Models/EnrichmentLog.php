<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EnrichmentLog extends Model
{
    public $timestamps = false;

    protected $casts = [
        'input' => 'array',
        'output' => 'array',
    ];

    protected $fillable = [
        'enrichment_run_id',
        'artist_id',
        'step',
        'status',
        'input',
        'output',
        'message',
        'duration_ms',
        'created_at',
    ];

    public function run()
    {
        return $this->belongsTo(EnrichmentRun::class, 'enrichment_run_id');
    }
}
