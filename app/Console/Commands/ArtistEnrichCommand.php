<?php

namespace App\Console\Commands;

use App\Models\Artist;
use App\Models\EnrichmentRun;
use App\Services\AggregatorClient;
use App\Services\ArtistEnrichmentService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ArtistEnrichCommand extends Command
{
    protected $signature = 'artist:enrich
                            {--full-reindex : Process all artists, ignoring last_enriched_at}
                            {--limit= : Limit number of artists to process}
                            {--artist-id=* : Process one or more artists by AIC agent ID}
                            {--since= : Override the since date for incremental mode}
                            {--min-confidence=50 : Minimum confidence threshold (0-100)}
                            {--dry-run : Do not persist changes}';

    protected $description = 'Enrich artists with external vocabulary IDs from Wikidata, VIAF, and other sources.';

    protected ArtistEnrichmentService $service;
    protected AggregatorClient $aggregator;
    protected ?EnrichmentRun $run = null;
    protected array $stats = [];

    public function __construct(ArtistEnrichmentService $service, AggregatorClient $aggregator)
    {
        parent::__construct();
        $this->service = $service;
        $this->aggregator = $aggregator;
    }

    public function handle(): int
    {
        $isDryRun = $this->option('dry-run');
        $isFull = $this->option('full-reindex');
        $limit = $this->option('limit') ? (int) $this->option('limit') : null;
        $artistIds = $this->option('artist-id') ?: [];
        $artistIds = array_map('intval', $artistIds);
        $minConfidence = (int) $this->option('min-confidence');

        // Override config for this run
        config(['artist-enrichment.matching.min_confidence' => $minConfidence]);

        $hasArtistIds = !empty($artistIds);
        $mode = $this->determineMode($isFull, $hasArtistIds, $limit);

        if (!$isDryRun) {
            $this->run = $this->createRun($mode, $artistIds, $limit);
            $this->service->setRun($this->run);
        }

        $this->info("Artist Enrich - Mode: {$mode}" . ($isDryRun ? ' [DRY RUN]' : ''));
        if ($hasArtistIds) {
            $this->info("Target artists: " . count($artistIds));
        }

        $this->stats = [
            'processed' => 0, 'matched' => 0, 'no_match' => 0,
            'multiple_candidates' => 0, 'errors' => 0, 'skipped' => 0,
        ];

        try {
            if ($hasArtistIds) {
                foreach ($artistIds as $artistId) {
                    try {
                        $this->enrichSingleArtist($artistId);
                    } catch (\Exception $e) {
                        $this->stats['errors']++;
                        $this->warn("Artist {$artistId}: {$e->getMessage()}");
                    }
                }
            } else {
                $this->enrichBatch($mode, $isFull, $limit);
            }
        } catch (\Exception $e) {
            $this->error('Fatal error: ' . $e->getMessage());
            $this->finalizeRun('failed');
            return 1;
        }

        $this->finalizeRun('completed');
        $this->printSummary();

        return 0;
    }

    protected function determineMode(bool $isFull, bool $hasArtistIds, ?int $limit): string
    {
        if ($hasArtistIds) {
            return 'single';
        }
        if ($isFull) {
            return 'full';
        }
        if ($limit) {
            return 'limit';
        }
        return 'incremental';
    }

    protected function createRun(string $mode, array $artistIds, ?int $limit): EnrichmentRun
    {
        $params = [
            'since' => $this->option('since'),
            'full_reindex' => $this->option('full-reindex'),
            'min_confidence' => (int) $this->option('min-confidence'),
        ];

        if (!empty($artistIds)) {
            $params['artist_ids'] = $artistIds;
        }
        if ($limit) {
            $params['limit'] = $limit;
        }

        return EnrichmentRun::create([
            'command' => 'artist:enrich',
            'mode' => $mode,
            'parameters' => $params,
            'started_at' => now(),
            'status' => 'running',
        ]);
    }

    protected function enrichSingleArtist(int $artistId): void
    {
        $this->info("Fetching artist ID: {$artistId}");

        $data = $this->aggregator->fetchAgent($artistId);

        if (!$data) {
            $this->error("Artist {$artistId} not found in aggregator.");
            $this->stats['errors']++;
            return;
        }

        $artist = $this->service->enrich($data);
        $this->stats['processed']++;
        $this->incrementStatByStatus($artist->enrichment_status);

        $this->info("Artist {$artistId} ({$artist->title}): {$artist->enrichment_status}");

        if ($artist->wikidata_id) {
            $rows = [['wikidata', $artist->wikidata_id]];
            if ($artist->vocab_ids) {
                $rows = array_merge($rows, $this->formatVocabTable($artist->vocab_ids));
            }
            $this->table(['Vocabulary', 'ID'], $rows);
        } elseif ($artist->vocab_ids) {
            $this->table(['Vocabulary', 'ID'], $this->formatVocabTable($artist->vocab_ids));
        }

        if ($this->output->isVerbose()) {
            $this->showDetails($artistId);
        }
    }

    protected function showDetails(int $artistId): void
    {
        if (!$this->run) {
            return;
        }

        $logs = \App\Models\EnrichmentLog::where('enrichment_run_id', $this->run->id)
            ->where('artist_id', $artistId)
            ->orderBy('created_at')
            ->get();

        foreach ($logs as $log) {
            if ($log->step === 'enrich_complete') {
                continue;
            }

            $out = $log->output;

            if ($log->step === 'fuzzy_match') {
                $in = $log->input;
                $this->line(sprintf(
                    "  <comment>Artist:</comment> %s  <comment>born:</comment> %s  <comment>died:</comment> %s",
                    $in['artist'] ?? '?',
                    $in['birth'] ?? '?',
                    $in['death'] ?? '?'
                ));
                $this->line(sprintf(
                    "  <comment>Threshold:</comment> %s  <comment>Best:</comment> %s (score %s)",
                    $out['threshold'] ?? '?',
                    $out['best_qid'] ?? '?',
                    $out['best_score'] ?? '?'
                ));
                $this->line('');

                $header = ['Q-ID', 'Score', 'Label', 'Born', 'Died', 'Works'];
                $rows = [];
                foreach ($out['scores'] ?? [] as $qid => $s) {
                    $mark = ($qid === ($out['best_qid'] ?? '')) ? ' *' : '';
                    $rows[] = [
                        $qid . $mark,
                        $s['score'] ?? 0,
                        mb_strlen($s['label'] ?? '') > 35 ? mb_substr($s['label'], 0, 32) . '…' : ($s['label'] ?? ''),
                        $s['birth'] ?? '-',
                        $s['death'] ?? '-',
                        $s['works'] ?? 0,
                    ];
                }
                $this->table($header, $rows);
                $this->line('  <comment>* best candidate</comment>');

                // Show matched work titles for the best candidate
                $best = $out['best_qid'] ?? '';
                $workLabels = $out['scores'][$best]['work_labels'] ?? [];
                if ($workLabels) {
                    foreach ($workLabels as $w) {
                        $this->line("  <comment>↳</comment> $w");
                    }
                }
            } elseif (in_array($log->step, ['gnd_fallback', 'bnf_fallback'])) {
                $count = $out['candidates'] ?? 0;
                $status = $log->status === 'match' ? 'matched' : 'no match';
                $this->line("  <comment>{$log->step}:</comment> {$count} candidates, {$status}");
            } elseif ($log->step === 'fallbacks_exhausted') {
                $tried = implode(' → ', $out['sources_tried'] ?? []);
                $this->line("  <comment>Fallbacks:</comment> {$tried} — all exhausted");
            }
        }
    }

    protected function enrichBatch(string $mode, bool $isFull, ?int $limit): void
    {
        $since = $this->resolveSinceDate($mode, $isFull);
        $apiParams = [];

        if ($since) {
            $apiParams['query']['range']['source_updated_at']['gte'] = $since->toIso8601String();
            $this->info("Fetching artists updated since: {$since->toDateTimeString()}");
        } else {
            $this->info('Fetching all artists (full reindex)');
        }

        $count = 0;
        $bar = $this->output->createProgressBar();
        $bar->setFormat(' %current%/%max% [%bar%] %percent:3s%% — %message%');

        foreach ($this->aggregator->fetchArtists($apiParams) as $artistData) {
            if ($limit && $count >= $limit) {
                break;
            }

            $bar->setMessage($artistData['title'] ?? "ID {$artistData['id']}");

            try {
                $artist = $this->service->enrich($artistData);
                $this->stats['processed']++;
                $this->incrementStatByStatus($artist->enrichment_status);

                if ($this->output->isVerbose()) {
                    $this->showDetails($artistData['id']);
                }
            } catch (\Exception $e) {
                $this->stats['errors']++;
                $this->warn("Error on artist {$artistData['id']}: {$e->getMessage()}");
            }

            $count++;
            $bar->advance();

            // Persist run stats every 50 artists
            if ($this->run && $count % 50 === 0) {
                $this->persistRunStats();
            }
        }

        $bar->finish();
        $this->newLine();
    }

    protected function resolveSinceDate(string $mode, bool $isFull): ?Carbon
    {
        // CLI --since= override
        if ($this->option('since')) {
            try {
                return Carbon::parse($this->option('since'));
            } catch (\Exception $e) {
                $this->warn('Cannot parse --since date, using default behavior.');
            }
        }

        // Full reindex: no since filter
        if ($isFull || $mode === 'full' || $mode === 'limit') {
            return null;
        }

        // Incremental: use last successful run time
        $lastRun = EnrichmentRun::where('command', 'artist:enrich')
            ->where('status', 'completed')
            ->whereNotNull('completed_at')
            ->orderBy('completed_at', 'desc')
            ->first();

        return $lastRun ? $lastRun->completed_at : null;
    }

    protected function incrementStatByStatus(string $status): void
    {
        switch ($status) {
            case 'matched':
                $this->stats['matched']++;
                break;
            case 'no_match':
                $this->stats['no_match']++;
                break;
            case 'multiple_candidates':
                $this->stats['multiple_candidates']++;
                break;
            case 'conflict':
            case 'error':
                $this->stats['errors']++;
                break;
            default:
                $this->stats['skipped']++;
        }
    }

    protected function persistRunStats(): void
    {
        if (!$this->run) {
            return;
        }

        $this->run->update([
            'processed' => $this->stats['processed'],
            'matched' => $this->stats['matched'],
            'no_match' => $this->stats['no_match'],
            'multiple_candidates' => $this->stats['multiple_candidates'],
            'errors' => $this->stats['errors'],
        ]);
    }

    protected function finalizeRun(string $status): void
    {
        if (!$this->run) {
            return;
        }

        $this->run->update([
            'status' => $status,
            'completed_at' => now(),
            'total_artists' => $this->stats['processed'],
            'processed' => $this->stats['processed'],
            'matched' => $this->stats['matched'],
            'no_match' => $this->stats['no_match'],
            'multiple_candidates' => $this->stats['multiple_candidates'],
            'errors' => $this->stats['errors'],
            'summary' => [
                'match_rate' => $this->stats['processed'] > 0
                    ? round(($this->stats['matched'] / $this->stats['processed']) * 100, 1)
                    : 0,
                'duration_sec' => $this->run->started_at
                    ? now()->diffInSeconds($this->run->started_at)
                    : 0,
            ],
        ]);
    }

    protected function printSummary(): void
    {
        $this->newLine();
        $this->info('Enrichment complete.');

        $this->table(
            ['Metric', 'Count'],
            [
                ['Processed', $this->stats['processed']],
                ['Matched', $this->stats['matched']],
                ['No Match', $this->stats['no_match']],
                ['Multiple Candidates', $this->stats['multiple_candidates']],
                ['Errors / Conflicts', $this->stats['errors']],
                ['Match Rate', $this->stats['processed'] > 0
                    ? round(($this->stats['matched'] / $this->stats['processed']) * 100, 1) . '%'
                    : 'N/A'],
            ]
        );
    }

    protected function formatVocabTable(array $vocabIds): array
    {
        $rows = [];
        foreach ($vocabIds as $vocab => $id) {
            $rows[] = [$vocab, $id];
        }
        return $rows;
    }
}
