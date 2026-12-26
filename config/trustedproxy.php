<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted Proxies
    |--------------------------------------------------------------------------
    |
    | The networks of the proxies in front of the app, separated by commas.
    | Their X-Forwarded-For header says who the caller is. Without one, no
    | header is believed, and the caller is whoever opened the connection.
    |
    */

    'proxies' => env('TRUSTED_PROXIES'),

];
