<?php

namespace App\Services;

use App\Models\Artist;
use App\Models\EnrichmentRun;
use App\Models\EnrichmentLog;
use Illuminate\Support\Facades\Log;

/**
 * Orchestrates the full enrichment pipeline for a single artist.
 */
class ArtistEnrichmentService
{
    protected WikidataService $wikidata;
    protected FuzzyMatcher $matcher;
    protected AggregatorClient $aggregator;
    protected GndService $gnd;

    protected ?EnrichmentRun $currentRun = null;

    public function __construct(
        WikidataService $wikidata,
        FuzzyMatcher $matcher,
        AggregatorClient $aggregator,
        GndService $gnd
    ) {
        $this->wikidata = $wikidata;
        $this->matcher = $matcher;
        $this->aggregator = $aggregator;
        $this->gnd = $gnd;
    }

    /**
     * Set the current enrichment run for logging.
     */
    public function setRun(EnrichmentRun $run): void
    {
        $this->currentRun = $run;
    }

    /**
     * Enrich a single artist. Returns the updated Artist model.
     */
    public function enrich(array $artistData): Artist
    {
        $start = microtime(true);

        $artist = Artist::updateOrCreate(
            ['id' => $artistData['id']],
            $this->mapArtistData($artistData)
        );

        $artistArray = $artist->toArray();

        // Phase 1: Wikidata search
        $candidates = $this->searchWikidata($artistArray);

        if (!empty($candidates)) {
            // Phase 2: Fetch full entity data
            $entities = $this->fetchEntities($candidates, $artistArray);

            // Phase 3: Fuzzy match
            $artworks = $this->getArtworksForCrossRef($artist->id);
            $matchResult = $this->matchCandidates($artistArray, $entities, $artworks);

            if ($matchResult) {
                $this->storeMatch($artist, $matchResult, $entities);
            } else {
                // Phase 4: Fallback chain
                $this->enrichViaFallbacks($artist, $artistArray);
            }
        } else {
            // No Wikidata candidates — try fallbacks
            $this->enrichViaFallbacks($artist, $artistArray);
        }

        $artist->last_enriched_at = now();
        $artist->save();

        $elapsed = (int) ((microtime(true) - $start) * 1000);
        $this->logStep($artist->id, 'enrich_complete', 'success', [], $artist->toArray(), null, $elapsed);

        return $artist;
    }

    /**
     * Phase 1: Search Wikidata for candidate entities.
     */
    protected function searchWikidata(array $artist): array
    {
        $start = microtime(true);
        $found = [];

        // Search by primary title
        $results = $this->wikidata->searchEntities($artist['title'], 5);
        $found = $this->mergeCandidates($found, $results);

        // SPARQL fallback: catch entities missed by search (no Wikipedia article = low rank)
        $sparqlResults = $this->wikidata->sparqlQuery(
            $artist['title'],
            $artist['birth_date'] ?? null,
            $artist['death_date'] ?? null
        );
        $sparqlFound = [];
        foreach ($sparqlResults as $binding) {
            $qid = $this->extractQidFromBinding($binding);
            if ($qid && !isset($this->indexCandidates($found)[$qid])) {
                $sparqlFound[] = [
                    'id' => $qid,
                    'label' => $binding['itemLabel']['value'] ?? $artist['title'],
                    'description' => '',
                ];
            }
        }
        // Prepend SPARQL results (date-matched) before search results
        $found = array_merge($sparqlFound, $found);

        // Search by alt_titles
        $altTitles = $artist['alt_titles'] ?? [];
        foreach ($altTitles as $alt) {
            if (is_string($alt) && strlen(trim($alt)) > 0 && $alt !== $artist['title']) {
                $results = $this->wikidata->searchEntities($alt, 3);
                $found = $this->mergeCandidates($found, $results);
                if (count($found) >= 10) {
                    break;
                }
            }
        }

        $elapsed = (int) ((microtime(true) - $start) * 1000);
        $this->logStep(
            $artist['id'],
            'search_candidates',
            count($found) > 0 ? 'success' : 'no_results',
            ['title' => $artist['title'], 'alt_titles' => $altTitles],
            ['count' => count($found), 'candidates' => array_slice($found, 0, 10)],
            null,
            $elapsed
        );

        return $found;
    }

    /**
     * Phase 2: Fetch full entity data for candidate Q-IDs.
     * Also fetches labels for notable works for deep cross-reference.
     */
    protected function fetchEntities(array $candidates, array $artist): array
    {
        $start = microtime(true);

        $topIds = array_slice(array_column($candidates, 'id'), 0, 8);

        if (empty($topIds)) {
            return [];
        }

        $entities = $this->wikidata->getEntities($topIds);

        // Pre-fetch notable work labels for deep cross-reference
        foreach ($entities as $qid => &$entity) {
            $notableQids = $this->wikidata->extractNotableWorks($entity);
            if (!empty($notableQids)) {
                $entity['_notable_work_labels'] = $this->wikidata->fetchNotableWorkLabels($notableQids);
            }
        }
        unset($entity);

        $elapsed = (int) ((microtime(true) - $start) * 1000);
        $this->logStep(
            $artist['id'],
            'fetch_entities',
            !empty($entities) ? 'success' : 'empty',
            ['qids' => $topIds],
            ['count' => count($entities)],
            null,
            $elapsed
        );

        return $entities;
    }

    /**
     * Phase 3: Score candidates and find best match.
     */
    protected function matchCandidates(array $artist, array $entities, array $artworks): ?array
    {
        if (empty($entities)) {
            return null;
        }

        $start = microtime(true);
        $bestScore = 0;
        $bestCandidate = null;
        $allScores = [];

        foreach ($entities as $qid => $entity) {
            $candidate = $this->normalizeEntity($entity, $qid);

            $score = $this->matcher->score($artist, $candidate, $artworks);
            $allScores[$qid] = [
                'score' => $score,
                'label' => $candidate['label'] ?: 'unknown',
                'birth' => $candidate['_birth_date'] ?? null,
                'death' => $candidate['_death_date'] ?? null,
                'works' => count($candidate['_notable_works'] ?? []),
                'work_labels' => $this->getMatchedWorkTitles($artworks, $candidate['_notable_work_labels'] ?? []),
            ];

            if ($score > $bestScore) {
                $bestScore = $score;
                $bestCandidate = $qid;
            }
        }

        $minConfidence = config('artist-enrichment.matching.min_confidence', 50);

        // Adjust threshold when artist has no dates (factory, workshop, etc.)
        // Available points: 40 name + 20 artworks = 60. Scale threshold proportionally.
        $hasDates = !empty($artist['birth_date']) || !empty($artist['death_date']);
        if (!$hasDates) {
            $minConfidence = (int) round($minConfidence * 60 / 100);
        }

        $isMatch = $bestScore >= $minConfidence;

        $elapsed = (int) ((microtime(true) - $start) * 1000);
        $this->logStep(
            $artist['id'],
            'fuzzy_match',
            $isMatch ? 'match' : 'below_threshold',
            [
                'artist' => $artist['title'],
                'birth' => $artist['birth_date'] ?? null,
                'death' => $artist['death_date'] ?? null,
            ],
            [
                'scores' => $allScores,
                'best_score' => $bestScore,
                'best_qid' => $bestCandidate,
                'threshold' => $minConfidence,
            ],
            null,
            $elapsed
        );

        if ($isMatch && $bestCandidate) {
            return [
                'qid' => $bestCandidate,
                'score' => $bestScore,
                'vocab_ids' => $this->wikidata->extractVocabIds($entities[$bestCandidate]),
                'wikidata_birth' => $this->wikidata->extractDates($entities[$bestCandidate])['birth_date'] ?? null,
                'wikidata_death' => $this->wikidata->extractDates($entities[$bestCandidate])['death_date'] ?? null,
            ];
        }

        return null;
    }

    /**
     * Phase 4: Fallback chain. GND (German) provides linked VIAF/ISNI/LCCN.
     */
    protected function enrichViaFallbacks(Artist $artist, array $artistArray): void
    {
        $title = $artistArray['title'];

        if ($this->tryGndFallback($artist, $title, $artistArray)) {
            return;
        }

        $artist->enrichment_status = 'no_match';
        $artist->match_source = null;

        $this->logStep(
            $artist->id,
            'fallbacks_exhausted',
            'no_match',
            ['title' => $title],
            ['sources_tried' => ['gnd']],
            null,
            null
        );
    }

    protected function tryGndFallback(Artist $artist, string $title, array $artistArray): bool
    {
        $start = microtime(true);
        $results = $this->gnd->search($title);

        if (empty($results)) {
            $this->logFallbackAttempt($artist, 'gnd', [], $start);
            return false;
        }

        $best = $this->bestNameMatch($results, $title, function ($r) {
            return $r['label'] ?? '';
        });

        if ($best && $best['score'] > 80) {
            $gndId = $this->gnd->extractGndId($best['result']);
            if ($gndId) {
                $record = $this->gnd->getRecord($gndId);
                $linkedIds = $record ? $this->gnd->extractLinkedIds($record) : ['gnd' => $gndId];

                // Cross-check birth date if available in GND record and aggregator
                if ($record && !empty($artistArray['birth_date'])) {
                    $gndBirth = $record['dateOfBirth'][0] ?? null;
                    if ($gndBirth && (int) substr($gndBirth, 0, 4) !== (int) $artistArray['birth_date']) {
                        $this->logFallbackAttempt($artist, 'gnd', ['birth_mismatch' => true], $start);
                        return false;
                    }
                }

                $this->applyFallbackMatch($artist, 'gnd', $linkedIds, $best['score'] / 100, [
                    'gnd_id' => $gndId,
                    'linked' => array_keys($linkedIds),
                ], $start);
                return true;
            }
        }

        $this->logFallbackAttempt($artist, 'gnd', ['candidates' => count($results)], $start);
        return false;
    }

    /**
     * Find the best name match from a set of results.
     */
    protected function bestNameMatch(array $results, string $title, callable $nameExtractor): ?array
    {
        $bestScore = 0;
        $bestResult = null;

        foreach ($results as $result) {
            $name = $nameExtractor($result);
            if (empty($name)) {
                continue;
            }

            $sim = 0;
            similar_text($this->matcher->normalize($title), $this->matcher->normalize($name), $sim);

            if ($sim > $bestScore) {
                $bestScore = $sim;
                $bestResult = $result;
            }
        }

        return $bestResult ? ['score' => $bestScore, 'result' => $bestResult] : null;
    }

    /**
     * Check if two names match above a similarity threshold.
     */
    protected function nameMatch(string $query, string $candidate, float $threshold = 80): bool
    {
        $sim = 0;
        similar_text($this->matcher->normalize($query), $this->matcher->normalize($candidate), $sim);
        return $sim >= $threshold;
    }

    /**
     * Apply a successful fallback match to the artist record.
     */
    protected function applyFallbackMatch(Artist $artist, string $source, array $vocabIds, float $confidence, array $logData, float $startTime): void
    {
        $artist->vocab_ids = $vocabIds;
        $artist->enrichment_status = 'matched';
        $artist->match_source = $source;
        $artist->match_confidence = $confidence;

        $this->logStep(
            $artist->id,
            "{$source}_fallback",
            'match',
            ['title' => $artist->title],
            $logData,
            null,
            (int) ((microtime(true) - $startTime) * 1000)
        );
    }

    /**
     * Log a failed fallback attempt.
     */
    protected function logFallbackAttempt(Artist $artist, string $source, array $data, float $startTime): void
    {
        $this->logStep(
            $artist->id,
            "{$source}_fallback",
            'no_match',
            ['title' => $artist->title],
            $data,
            null,
            (int) ((microtime(true) - $startTime) * 1000)
        );
    }

    /**
     * Store match results on the artist record.
     */
    protected function storeMatch(Artist $artist, array $matchResult, array $entities): void
    {
        // Check for ULAN conflict
        $existingUlan = $artist->ulan_id ?? null;
        $wikidataUlan = $matchResult['vocab_ids']['ulan'] ?? null;

        if ($existingUlan && $wikidataUlan && $existingUlan != $wikidataUlan) {
            // Conflict: existing ULAN differs from Wikidata
            $artist->enrichment_status = 'conflict';
            $this->currentRun?->incrementCounter('errors');

            $this->logStep(
                $artist->id,
                'store',
                'conflict',
                ['existing_ulan' => $existingUlan, 'wikidata_ulan' => $wikidataUlan],
                $matchResult['vocab_ids'],
                'ULAN conflict: existing vs Wikidata mismatch',
                null
            );
            return;
        }

        // Multiple candidates check
        $scores = $entities[$matchResult['qid']]['_scores'] ?? [$matchResult['qid'] => $matchResult['score']];

        if (count($scores) > 1) {
            // Check if second-best is close
            arsort($scores);
            $values = array_values($scores);
            if (count($values) > 1 && ($values[0] - $values[1]) < 10) {
                $artist->enrichment_status = 'multiple_candidates';
                $this->currentRun?->incrementCounter('multiple_candidates');
            } else {
                $artist->enrichment_status = 'matched';
                $this->currentRun?->incrementCounter('matched');
            }
        } else {
            $artist->enrichment_status = 'matched';
            $this->currentRun?->incrementCounter('matched');
        }

        $artist->wikidata_id = $matchResult['qid'];
        $artist->vocab_ids = $matchResult['vocab_ids'];
        $artist->match_confidence = $matchResult['score'] / 100;
        $artist->match_source = 'wikidata';

        $this->logStep(
            $artist->id,
            'store',
            'success',
            ['qid' => $matchResult['qid']],
            $matchResult['vocab_ids'],
            null,
            null
        );
    }

    /**
     * Fetch artwork titles for cross-reference matching.
     */
    protected function getArtworksForCrossRef(int $artistId): array
    {
        $artworks = $this->aggregator->fetchArtworksForArtist($artistId, 20);
        return array_column($artworks, 'title');
    }

    /**
     * Normalize a Wikidata entity for the matcher.
     */
    protected function normalizeEntity(array $entity, string $qid): array
    {
        $dates = $this->wikidata->extractDates($entity);
        $label = $this->wikidata->extractLabel($entity);
        $aliases = $this->wikidata->extractAliases($entity);

        return [
            'label' => $label,
            'aliases' => $aliases,
            '_birth_date' => $dates['birth_date'],
            '_death_date' => $dates['death_date'],
            '_notable_works' => $this->wikidata->extractNotableWorks($entity),
            '_notable_work_labels' => $entity['_notable_work_labels'] ?? [],
        ];
    }

    /**
     * Merge and deduplicate candidate search results.
     */
    protected function mergeCandidates(array $existing, array $new): array
    {
        $indexed = [];
        foreach ($existing as $c) {
            $indexed[$c['id']] = $c;
        }
        foreach ($new as $c) {
            if (!isset($indexed[$c['id']])) {
                $indexed[$c['id']] = $c;
            }
        }
        return array_values($indexed);
    }

    /**
     * Index candidates by Q-ID for O(1) lookup.
     */
    protected function indexCandidates(array $candidates): array
    {
        $indexed = [];
        foreach ($candidates as $c) {
            if (isset($c['id'])) {
                $indexed[$c['id']] = $c;
            }
        }
        return $indexed;
    }

    /**
     * Extract Q-ID from a SPARQL binding.
     */
    protected function extractQidFromBinding(array $binding): ?string
    {
        $uri = $binding['item']['value'] ?? '';
        if (preg_match('#/(Q\\d+)$#', $uri, $m)) {
            return $m[1];
        }
        return null;
    }

    /**
     * Find which aggregator artwork titles cross-reference with Wikidata notable work labels.
     */
    protected function getMatchedWorkTitles(array $artworks, array $notableLabels): array
    {
        $matched = [];
        $norm = [$this->matcher, 'normalize'];

        foreach ($artworks as $artworkTitle) {
            if (empty($artworkTitle)) {
                continue;
            }
            $an = $norm($artworkTitle);

            foreach ($notableLabels as $qid => $label) {
                if (empty($label)) {
                    continue;
                }
                $ln = $norm($label);

                if ($an === $ln || (strlen($an) > 5 && (str_contains($ln, $an) || str_contains($an, $ln)))) {
                    $matched[] = $artworkTitle . ' ≈ ' . $label;
                    break;
                }
            }
        }

        return $matched;
    }

    /**
     * Map aggregator artist data to local Artist table fields.
     */
    protected function mapArtistData(array $data): array
    {
        return [
            'id' => $data['id'],
            'title' => $data['title'] ?? null,
            'sort_title' => $data['sort_title'] ?? null,
            'alt_titles' => $data['alt_titles'] ?? null,
            'birth_date' => $data['birth_date'] ?? null,
            'death_date' => $data['death_date'] ?? null,
            'description' => $data['description'] ?? null,
            'source_updated_at' => $data['source_updated_at'] ?? null,
        ];
    }

    /**
     * Write a step log entry.
     */
    protected function logStep(
        int $artistId,
        string $step,
        string $status,
        array $input = [],
        array $output = [],
        ?string $message = null,
        ?int $durationMs = null
    ): void {
        if (!$this->currentRun) {
            return;
        }

        try {
            EnrichmentLog::create([
                'enrichment_run_id' => $this->currentRun->id,
                'artist_id' => $artistId,
                'step' => $step,
                'status' => $status,
                'input' => $input,
                'output' => $output,
                'message' => $message,
                'duration_ms' => $durationMs,
                'created_at' => now(),
            ]);
        } catch (\Exception $e) {
            Log::warning('Failed to write enrichment log', [
                'artist_id' => $artistId,
                'step' => $step,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
