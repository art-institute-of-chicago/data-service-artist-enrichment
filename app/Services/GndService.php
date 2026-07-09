<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * GND (Gemeinsame Normdatei — German National Library) fallback search.
 * Uses lobid.org API which wraps GND data.
 */
class GndService
{
    protected string $baseUrl = 'https://lobid.org/gnd';

    /**
     * Search GND by name via lobid.org.
     * Returns candidate records with GND IDs.
     */
    public function search(string $query): array
    {
        $response = Http::timeout(10)
            ->withHeaders(['Accept' => 'application/json'])
            ->get("{$this->baseUrl}/search", [
                'q' => $query,
                'filter' => 'type:DifferentiatedPerson',
                'size' => 10,
                'format' => 'json:suggest',
            ]);

        if (!$response->successful()) {
            Log::warning('GND search failed', ['query' => $query, 'status' => $response->status()]);
            return [];
        }

        $results = $response->json();
        return $results ?? [];
    }

    /**
     * Get detailed record for a GND ID.
     */
    public function getRecord(string $gndId): ?array
    {
        $response = Http::timeout(10)
            ->withHeaders(['Accept' => 'application/json'])
            ->get("{$this->baseUrl}/{$gndId}.json");

        if (!$response->successful()) {
            return null;
        }

        return $response->json();
    }

    /**
     * Extract GND ID from lobid result URL like https://d-nb.info/gnd/118522612
     */
    public function extractGndId(array $result): ?string
    {
        $id = $result['id'] ?? '';
        if (preg_match('#/gnd/([0-9X\-]+)$#', $id, $m)) {
            return $m[1];
        }
        return null;
    }

    /**
     * Collect all name variants from a GND record.
     */
    public function getCandidateNames(array $result): array
    {
        return array_filter([
            $result['preferredName'] ?? '',
            ...array_column($result['variantName'] ?? [], 'name'),
        ]);
    }

    /**
     * Extract vocabulary IDs from GND related links (VIAF, ISNI, LCCN, etc.).
     * lobid provides sameAs links.
     */
    public function extractLinkedIds(array $record): array
    {
        $vocabIds = [];
        $sameAs = $record['sameAs'] ?? [];

        foreach ($sameAs as $link) {
            $url = $link['id'] ?? '';

            if (preg_match('#viaf\.org/viaf/(\d+)#', $url, $m)) {
                $vocabIds['viaf'] = $m[1];
            } elseif (preg_match('#isni\.org/isni/([\dxX]+)#', $url, $m)) {
                $vocabIds['isni'] = $m[1];
            } elseif (preg_match('#id\.loc\.gov/authorities/names/([a-z0-9]+)#', $url, $m)) {
                $vocabIds['lccn'] = $m[1];
            } elseif (preg_match('#wikidata\.org/(?:entity|wiki)/(Q\d+)#', $url, $m)) {
                $vocabIds['wikidata'] = $m[1];
            }
        }

        return $vocabIds;
    }
}
