<?php

namespace App\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * HTTP client for the data-aggregator API.
 */
class AggregatorClient
{
    protected string $baseUrl;
    protected ?string $hostHeader;

    public function __construct()
    {
        $this->baseUrl = rtrim(config('artist-enrichment.aggregator.base_url'), '/');
        $this->hostHeader = config('artist-enrichment.aggregator.host_header');
    }

    /**
     * Fetch artists (agents who have artworks) from aggregator.
     * Supports pagination and date filtering.
     */
    public function fetchArtists(array $params = []): \Generator
    {
        $defaults = [
            'limit' => config('artist-enrichment.aggregator.page_size', 100),
            'page' => 1,
            'sort' => 'id',
            'fields' => 'id,title,sort_title,alt_titles,birth_date,death_date,description,ulan_id,source_updated_at',
        ];

        $query = array_merge($defaults, $params);

        // Filter to only artists (agents with artworks)
        // Must use string 'true' — PHP boolean true becomes `1` in URL encoding,
        // which Elasticsearch rejects: "Can't parse boolean value [1], expected [true] or [false]"
        $artistFilter = ['term' => ['is_artist' => 'true']];

        if (!empty($params['query'])) {
            $query['query'] = [
                'bool' => [
                    'must' => [$artistFilter, $params['query']],
                ],
            ];
        } else {
            $query['query'] = $artistFilter;
        }

        while (true) {
            $response = $this->get('/agents/search', $query);

            if (!$response->successful()) {
                Log::error('Aggregator API error', [
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);
                break;
            }

            $data = $response->json();
            $artists = $data['data'] ?? [];

            if (empty($artists)) {
                break;
            }

            foreach ($artists as $artist) {
                yield $artist;
            }

            // Check pagination
            $pagination = $data['pagination'] ?? [];
            $currentPage = $pagination['current_page'] ?? $query['page'];
            $totalPages = $pagination['total_pages'] ?? 1;

            if ($currentPage >= $totalPages) {
                break;
            }

            $query['page'] = $currentPage + 1;
        }
    }

    /**
     * Fetch artworks for a specific artist.
     */
    public function fetchArtworksForArtist(int $artistId, int $limit = 20): array
    {
        $query = [
            'limit' => $limit,
            'fields' => 'id,title',
            'query' => ['term' => ['artist_id' => $artistId]],
        ];

        $response = $this->get('/artworks/search', $query);

        if (!$response->successful()) {
            return [];
        }

        return $response->json()['data'] ?? [];
    }

    /**
     * Fetch a single agent by ID.
     */
    public function fetchAgent(int $id): ?array
    {
        $query = [
            'fields' => 'id,title,sort_title,alt_titles,birth_date,death_date,description,ulan_id,source_updated_at',
        ];

        $response = $this->get("/agents/{$id}", $query);

        if (!$response->successful()) {
            return null;
        }

        return $response->json()['data'] ?? null;
    }

    protected function get(string $path, array $query = []): Response
    {
        $http = Http::timeout(config('artist-enrichment.aggregator.timeout', 30))
            ->retry(
                config('artist-enrichment.aggregator.retries', 3),
                config('artist-enrichment.aggregator.retry_delay', 1000)
            );

        if ($this->hostHeader) {
            $http->withHeader('Host', $this->hostHeader);
        }

        return $http->get("{$this->baseUrl}{$path}", $query);
    }
}
