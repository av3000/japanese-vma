<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Extra trusted proxy ranges
    |--------------------------------------------------------------------------
    |
    | Addresses or CIDR ranges of proxies that sit in front of the API next to the direct caller,
    | as a comma-separated list in TRUSTED_PROXIES. Website traffic reaches the API through the
    | frontend's nginx, so the client chain ends with nginx's public egress address; trusting that
    | range lets Laravel resolve the visitor's own address for per-visitor rate limits. Empty means
    | only the direct caller is trusted.
    |
    */

    'proxies_extra' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('TRUSTED_PROXIES', ''))
    ))),

];
