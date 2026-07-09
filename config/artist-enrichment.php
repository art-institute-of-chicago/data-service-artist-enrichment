<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Data Aggregator API
    |--------------------------------------------------------------------------
    */
    'aggregator' => [
        'base_url' => env('AGGREGATOR_API_URL', 'http://api-dev.artic.edu/api/v1'),
        'host_header' => env('AGGREGATOR_HOST_HEADER'),
        'timeout' => 30,
        'retries' => 3,
        'retry_delay' => 1000, // ms
        'page_size' => 100,
    ],

    /*
    |--------------------------------------------------------------------------
    | Wikidata
    |--------------------------------------------------------------------------
    */
    'wikidata' => [
        'api_url' => 'https://www.wikidata.org/w/api.php',
        'sparql_url' => 'https://query.wikidata.org/sparql',
        'user_agent' => 'AICArtistEnrichment/1.0 (engineering@artic.edu)',
        'timeout' => 15,
        'rate_limit' => 50, // requests per second (public endpoint limit ~60)
    ],

    /*
    |--------------------------------------------------------------------------
    | Matching
    |--------------------------------------------------------------------------
    */
    'matching' => [
        'min_confidence' => 50,      // out of 100
        'name_threshold' => 0.80,    // similar_text threshold for name
        'date_fuzzy_years' => 1,     // ± years for birth/death match
        'recheck_days' => 30,        // re-enrich after N days
    ],

    /*
    |--------------------------------------------------------------------------
    | Wikidata Property Map
    |--------------------------------------------------------------------------
    | Maps vocabulary names to Wikidata property IDs.
    */
    'vocab_map' => [
        'viaf' => 'P214',
        'lccn' => 'P244',
        'isni' => 'P213',
        'ulan' => 'P245',
        'gnd' => 'P227',
        'rkdartists' => 'P650',
        'benezit' => 'P2843',
        'bnf' => 'P268',
        'ndl' => 'P349',
        'nla' => 'P409',
        'nkc' => 'P691',
        'selibr' => 'P906',
        'bibs' => 'P1015',
        'bne' => 'P950',
        'sikart' => 'P781',
        'nli' => 'P8189',
        'artnet' => 'P3782',
        'europeana' => 'P7704',
        'christies' => 'P4200',
        'invaluable' => 'P4927',
        'mutualart' => 'P6578',
        'saam' => 'P1795',
        'ngv' => 'P2041',
        'tate' => 'P7300',
        'te_papa' => 'P3544',
        'dbpedia' => null, // extracted from wikidata entity URL
    ],

    /*
    |--------------------------------------------------------------------------
    | Fallback Source APIs (used when Wikidata has no match)
    |--------------------------------------------------------------------------
    */
    'fallback_sources' => [
        'viaf' => [
            'url' => 'https://viaf.org/viaf/AutoSuggest',
            'timeout' => 10,
        ],
        'loc' => [
            'url' => 'https://id.loc.gov/search/',
            'timeout' => 10,
        ],
    ],
];
