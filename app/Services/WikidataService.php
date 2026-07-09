<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Wikidata API client using wbsearchentities, wbgetentities, and SPARQL.
 */
class WikidataService
{
    protected string $apiUrl;
    protected string $sparqlUrl;
    protected string $userAgent;

    public function __construct()
    {
        $this->apiUrl = config('artist-enrichment.wikidata.api_url');
        $this->sparqlUrl = config('artist-enrichment.wikidata.sparql_url');
        $this->userAgent = config('artist-enrichment.wikidata.user_agent', 'AICArtistEnrichment/1.0');
    }

    /**
     * Phase 1: Search for candidate entities by name.
     * Returns up to $limit candidate Q-IDs with labels and descriptions.
     */
    public function searchEntities(string $query, int $limit = 5, string $language = 'en'): array
    {
        $response = Http::timeout(15)
            ->withUserAgent($this->userAgent)
            ->get($this->apiUrl, [
                'action' => 'wbsearchentities',
                'search' => $query,
                'language' => $language,
                'limit' => $limit,
                'format' => 'json',
            ]);

        if (!$response->successful()) {
            Log::warning('Wikidata search failed', [
                'query' => $query,
                'status' => $response->status(),
            ]);
            return [];
        }

        return $response->json()['search'] ?? [];
    }

    /**
     * Phase 2: Fetch full entity data for one or more Q-IDs.
     * Returns claims (properties), labels, descriptions, aliases.
     */
    public function getEntities(array $ids): array
    {
        if (empty($ids)) {
            return [];
        }

        $response = Http::timeout(15)
            ->withUserAgent($this->userAgent)
            ->get($this->apiUrl, [
                'action' => 'wbgetentities',
                'ids' => implode('|', $ids),
                'props' => 'claims|labels|descriptions|aliases',
                'format' => 'json',
            ]);

        if (!$response->successful()) {
            Log::warning('Wikidata getEntities failed', [
                'ids' => $ids,
                'status' => $response->status(),
            ]);
            return [];
        }

        return $response->json()['entities'] ?? [];
    }

    /**
     * SPARQL query for disambiguation: find entities matching name + birth/death dates.
     */
    public function sparqlQuery(string $name, ?int $birthYear = null, ?int $deathYear = null): array
    {
        $birthFilter = '';
        $deathFilter = '';

        if ($birthYear) {
            $birthFilter = "?item wdt:P569 ?birth_date . FILTER(YEAR(?birth_date) >= {$birthYear} && YEAR(?birth_date) <= {$birthYear})";
        }
        if ($deathYear) {
            $deathFilter = "?item wdt:P570 ?death_date . FILTER(YEAR(?death_date) >= {$deathYear} && YEAR(?death_date) <= {$deathYear})";
        }

        $escapedName = addcslashes($name, '"');
        $query = <<<SPARQL
SELECT ?item ?itemLabel ?birth_date ?death_date WHERE {
  ?item wdt:P31 wd:Q5 .
  ?item rdfs:label "$escapedName"@en .
  $birthFilter
  $deathFilter
  SERVICE wikibase:label { bd:serviceParam wikibase:language "en". }
}
LIMIT 10
SPARQL;

        $response = Http::timeout(15)
            ->withUserAgent($this->userAgent)
            ->withHeaders(['Accept' => 'application/json'])
            ->get($this->sparqlUrl, ['query' => $query, 'format' => 'json']);

        if (!$response->successful()) {
            Log::warning('Wikidata SPARQL query failed', [
                'name' => $name,
                'status' => $response->status(),
            ]);
            return [];
        }

        return $response->json()['results']['bindings'] ?? [];
    }

    /**
     * Extract vocabulary IDs from Wikidata entity claims using the config property map.
     */
    public function extractVocabIds(array $entity): array
    {
        $vocabIds = [];
        $vocabMap = config('artist-enrichment.vocab_map', []);
        $claims = $entity['claims'] ?? [];

        foreach ($vocabMap as $vocab => $pid) {
            if ($pid === null) {
                continue;
            }

            if (isset($claims[$pid])) {
                $value = $claims[$pid][0]['mainsnak']['datavalue']['value'] ?? null;
                if ($value) {
                    // Normalize: some props return string, some return numeric
                    $vocabIds[$vocab] = is_array($value) ? ($value['id'] ?? $value) : $value;
                }
            }
        }

        return $vocabIds;
    }

    /**
     * Extract birth/death dates from claims.
     */
    public function extractDates(array $entity): array
    {
        $claims = $entity['claims'] ?? [];
        $dates = ['birth_date' => null, 'death_date' => null];

        // P569 = date of birth
        if (isset($claims['P569'])) {
            $raw = $claims['P569'][0]['mainsnak']['datavalue']['value']['time'] ?? null;
            if ($raw) {
                $dates['birth_date'] = $this->parseWikidataDate($raw);
            }
        }

        // P570 = date of death
        if (isset($claims['P570'])) {
            $raw = $claims['P570'][0]['mainsnak']['datavalue']['value']['time'] ?? null;
            if ($raw) {
                $dates['death_date'] = $this->parseWikidataDate($raw);
            }
        }

        return $dates;
    }

    /**
     * Extract notable works (P800) from claims.
     */
    public function extractNotableWorks(array $entity): array
    {
        $claims = $entity['claims'] ?? [];
        $works = [];

        if (isset($claims['P800'])) {
            foreach ($claims['P800'] as $claim) {
                $works[] = $claim['mainsnak']['datavalue']['value']['id'] ?? null;
            }
        }

        return array_values(array_filter($works));
    }

    /**
     * Fetch labels for notable work Q-IDs. Used for deep artwork cross-reference.
     * Returns array of [qid => label].
     */
    public function fetchNotableWorkLabels(array $qids): array
    {
        if (empty($qids)) {
            return [];
        }

        // Batch fetch labels only (no claims) — much lighter than wbgetentities full
        $response = \Illuminate\Support\Facades\Http::timeout(10)
            ->withUserAgent($this->userAgent)
            ->get($this->apiUrl, [
                'action' => 'wbgetentities',
                'ids' => implode('|', $qids),
                'props' => 'labels',
                'languages' => 'en',
                'format' => 'json',
            ]);

        if (!$response->successful()) {
            return [];
        }

        $labels = [];
        $entities = $response->json()['entities'] ?? [];

        foreach ($entities as $qid => $entity) {
            $labels[$qid] = $entity['labels']['en']['value'] ?? null;
        }

        return $labels;
    }

    /**
     * Extract the best available label from a Wikidata entity.
     * Tries: en, en-gb, en-ca, mul, then first available language.
     */
    public function extractLabel(array $entity): string
    {
        $labels = $entity['labels'] ?? [];

        // Priority order: en variants > mul > any language
        foreach (['en', 'en-gb', 'en-ca', 'mul'] as $lang) {
            if (!empty($labels[$lang]['value'])) {
                return $labels[$lang]['value'];
            }
        }

        // Fallback: first available
        foreach ($labels as $lang => $label) {
            if (!empty($label['value'])) {
                return $label['value'];
            }
        }

        return '';
    }

    /**
     * Extract aliases from a Wikidata entity, preferring English variants.
     */
    public function extractAliases(array $entity): array
    {
        $aliases = [];
        $aliasData = $entity['aliases'] ?? [];

        // Collect English-variant aliases first
        foreach (['en', 'en-gb', 'en-ca'] as $lang) {
            foreach ($aliasData[$lang] ?? [] as $alias) {
                if (!empty($alias['value'])) {
                    $aliases[] = $alias['value'];
                }
            }
        }

        // Add multilingual aliases
        foreach ($aliasData['mul'] ?? [] as $alias) {
            if (!empty($alias['value'])) {
                $aliases[] = $alias['value'];
            }
        }

        return array_values(array_unique($aliases));
    }

    protected function parseWikidataDate(string $raw): ?int
    {
        // Wikidata dates: +1960-00-00T00:00:00Z
        if (preg_match('/^[+-](\d{4})/', $raw, $m)) {
            return (int) $m[1];
        }
        return null;
    }
}
