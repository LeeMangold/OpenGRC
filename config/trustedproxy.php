<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted Proxies
    |--------------------------------------------------------------------------
    |
    | The reverse proxies, load balancers and WAFs allowed to tell OpenGRC the
    | visitor's IP address through the X-Forwarded-* headers. Accepts a comma
    | separated list of IP addresses and CIDR ranges. "private_ranges" stands
    | for loopback and private networks. Leave it empty to trust no proxy.
    |
    | "*" trusts every client, which lets anyone who can reach OpenGRC directly
    | fake their IP address.
    |
    */

    'proxies' => env('TRUSTED_PROXIES', 'private_ranges'),

];
