<?php

namespace App\Http\Controllers;

use App\Models\Artist;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ArtistEnrichmentApiController extends Controller
{
    /**
     * Paginated list of enriched artists.
     * Format matches what the aggregator's inbound transformer expects.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = min((int) ($request->input('limit', 100)), 500);

        $artists = Artist::query()
            ->where('enrichment_status', 'matched')
            ->orderBy('id')
            ->paginate($perPage);

        return response()->json([
            'data' => $artists->map(fn (Artist $a) => [
                'id' => $a->id,
                'title' => $a->title,
                'wikidata_id' => $a->wikidata_id,
                'vocab_ids' => $a->vocab_ids,
                'match_confidence' => $a->match_confidence,
                'match_source' => $a->match_source,
                'enrichment_status' => $a->enrichment_status,
                'last_enriched_at' => $a->last_enriched_at?->toIso8601String(),
                'updated_at' => $a->updated_at?->toIso8601String(),
            ])->all(),
            'pagination' => [
                'total' => $artists->total(),
                'limit' => $artists->perPage(),
                'offset' => ($artists->currentPage() - 1) * $artists->perPage(),
                'total_pages' => $artists->lastPage(),
                'current_page' => $artists->currentPage(),
            ],
        ]);
    }

    /**
     * Single artist by AIC agent ID.
     */
    public function show(int $id): JsonResponse
    {
        $artist = Artist::find($id);

        if (!$artist) {
            return response()->json(['error' => 'Not found'], 404);
        }

        return response()->json([
            'data' => [
                'id' => $artist->id,
                'title' => $artist->title,
                'wikidata_id' => $artist->wikidata_id,
                'vocab_ids' => $artist->vocab_ids,
                'match_confidence' => $artist->match_confidence,
                'match_source' => $artist->match_source,
                'enrichment_status' => $artist->enrichment_status,
                'last_enriched_at' => $artist->last_enriched_at?->toIso8601String(),
                'updated_at' => $artist->updated_at?->toIso8601String(),
            ],
        ]);
    }
}
