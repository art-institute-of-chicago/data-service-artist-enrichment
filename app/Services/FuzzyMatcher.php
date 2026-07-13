<?php

namespace App\Services;

/**
 * Fuzzy match scoring for artist disambiguation.
 * Scores: 0-100. >= 50 = confident match.
 */
class FuzzyMatcher
{
    protected int $minConfidence;

    public function __construct()
    {
        $this->minConfidence = config('artist-enrichment.matching.min_confidence', 50);
    }

    /**
     * Score a single Wikidata candidate against the aggregator artist data.
     *
     * @param array $artist     Aggregator artist data (title, alt_titles, birth_date, death_date)
     * @param array $candidate  Wikidata entity with labels, aliases, claims
     * @param array $artworks   Aggregator artwork titles for cross-reference
     * @return float            Score 0-100
     */
    public function score(array $artist, array $candidate, array $artworks = []): float
    {
        $score = 0;

        // Name match: 0-40 points
        $score += $this->scoreName($artist, $candidate);

        // Date match: 0-40 points
        $score += $this->scoreDates($artist, $candidate);

        // Artwork cross-reference: 0-20 points
        $score += $this->scoreArtworks($artworks, $candidate);

        return min(100, $score);
    }

    /**
     * Compare artist name + alt_titles against Wikidata labels + aliases.
     */
    protected function scoreName(array $artist, array $candidate): float
    {
        $artistNames = $this->getArtistNames($artist);
        $candidateNames = $this->getCandidateNames($candidate);

        $bestScore = 0;

        foreach ($artistNames as $artistName) {
            foreach ($candidateNames as $candidateName) {
                $artistNameNorm = $this->normalize($artistName);
                $candidateNameNorm = $this->normalize($candidateName);

                // Exact match after normalization
                if ($artistNameNorm === $candidateNameNorm) {
                    return 40;
                }

                // Very close (typos, diacritics)
                $levDist = levenshtein($artistNameNorm, $candidateNameNorm);
                $maxLen = max(strlen($artistNameNorm), strlen($candidateNameNorm));
                $levRatio = $maxLen > 0 ? 1 - ($levDist / $maxLen) : 0;

                if ($levRatio > 0.95) {
                    $bestScore = max($bestScore, 35);
                } elseif ($levRatio > 0.85) {
                    $bestScore = max($bestScore, 25);
                }

                // similar_text fallback
                $simPercent = 0;
                similar_text($artistNameNorm, $candidateNameNorm, $simPercent);

                if ($simPercent > 90) {
                    $bestScore = max($bestScore, 30);
                } elseif ($simPercent > 80) {
                    $bestScore = max($bestScore, 20);
                } elseif ($simPercent > 70) {
                    $bestScore = max($bestScore, 10);
                }

                // Contains match (e.g., "Monet" in "Claude Monet")
                if (str_contains($artistNameNorm, $candidateNameNorm) || str_contains($candidateNameNorm, $artistNameNorm)) {
                    if (strlen(min($artistNameNorm, $candidateNameNorm)) > 4) {
                        $bestScore = max($bestScore, 15);
                    }
                }
            }
        }

        return $bestScore;
    }

    /**
     * Compare birth/death dates.
     */
    protected function scoreDates(array $artist, array $candidate): float
    {
        $score = 0;
        $fuzzy = config('artist-enrichment.matching.date_fuzzy_years', 1);

        $artistBirth = $artist['birth_date'] ?? null;
        $artistDeath = $artist['death_date'] ?? null;
        $candidateBirth = $candidate['_birth_date'] ?? null;
        $candidateDeath = $candidate['_death_date'] ?? null;

        // Birth date scoring (0-20)
        if ($artistBirth && $candidateBirth) {
            $diff = abs((int) $artistBirth - (int) $candidateBirth);
            if ($diff === 0) {
                $score += 20;
            } elseif ($diff <= $fuzzy) {
                $score += 15;
            } elseif ($diff <= 5) {
                $score += 5;
            }
        }
        // If one side has no birth date, don't penalize

        // Death date scoring (0-20)
        if ($artistDeath && $candidateDeath) {
            $diff = abs((int) $artistDeath - (int) $candidateDeath);
            if ($diff === 0) {
                $score += 20;
            } elseif ($diff <= $fuzzy) {
                $score += 15;
            } elseif ($diff <= 5) {
                $score += 5;
            }
        }

        return $score;
    }

    /**
     * Cross-reference artwork titles with Wikidata notable works.
     * Fetches labels for P800 Q-IDs and compares against aggregator artwork titles.
     */
    protected function scoreArtworks(array $artworks, array $candidate): float
    {
        if (empty($artworks)) {
            return 0;
        }

        $notableWorks = $candidate['_notable_works'] ?? [];
        $notableLabels = $candidate['_notable_work_labels'] ?? [];

        if (empty($notableWorks)) {
            return 0;
        }

        // Base points for having notable works
        $score = min(5, count($notableWorks) * 2);

        // Deep compare: cross-reference actual artwork titles against notable work labels
        if (!empty($notableLabels)) {
            $matches = 0;
            foreach ($artworks as $artworkTitle) {
                if (empty($artworkTitle)) {
                    continue;
                }
                $artworkNorm = $this->normalize($artworkTitle);

                foreach ($notableLabels as $qid => $label) {
                    if (empty($label)) {
                        continue;
                    }
                    $labelNorm = $this->normalize($label);

                    // Exact match after normalization
                    if ($artworkNorm === $labelNorm) {
                        $matches++;
                        break;
                    }

                    // Contains match (e.g., "Water Lilies" in "Water Lilies, 1916")
                    if (strlen($artworkNorm) > 5 && (str_contains($labelNorm, $artworkNorm) || str_contains($artworkNorm, $labelNorm))) {
                        $matches++;
                        break;
                    }

                    // High similar_text
                    $sim = 0;
                    similar_text($artworkNorm, $labelNorm, $sim);
                    if ($sim > 85) {
                        $matches++;
                        break;
                    }
                }
            }

            // Each matched artwork adds points
            $score += min(15, $matches * 5);
        }

        return $score;
    }

    /**
     * Collect all name variants for the aggregator artist.
     */
    protected function getArtistNames(array $artist): array
    {
        $names = [];

        if (!empty($artist['title'])) {
            $names[] = $artist['title'];
        }
        if (!empty($artist['sort_title'])) {
            $names[] = $artist['sort_title'];
        }
        if (!empty($artist['alt_titles'])) {
            foreach ($artist['alt_titles'] as $alt) {
                if (is_string($alt) && strlen($alt) > 0) {
                    $names[] = $alt;
                }
            }
        }

        return array_unique($names);
    }

    /**
     * Collect all name variants for a Wikidata candidate (normalized entity).
     */
    protected function getCandidateNames(array $candidate): array
    {
        $names = [];

        if (!empty($candidate['label'])) {
            $names[] = $candidate['label'];
        }

        foreach ($candidate['aliases'] ?? [] as $alias) {
            if (is_string($alias) && strlen($alias) > 0) {
                $names[] = $alias;
            }
        }

        return array_values(array_filter(array_unique($names)));
    }

    /**
     * Normalize name for comparison: lowercase, strip punctuation, collapse whitespace.
     */
    public function normalize(string $str): string
    {
        $str = mb_strtolower(trim($str));
        $str = preg_replace('/[^\p{L}\p{N}\s]/u', '', $str);
        $str = preg_replace('/\s+/', ' ', $str);
        return trim($str);
    }
}
