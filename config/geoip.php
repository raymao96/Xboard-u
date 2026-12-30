<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Local MaxMind GeoLite2 Database Paths
    |--------------------------------------------------------------------------
    |
    | Paths may be absolute or relative to the application base directory.
    | The .mmdb files are intentionally excluded from Git.
    |
    */

    'city_db_path' => env('GEOIP_CITY_DB_PATH', 'storage/app/geoip/GeoLite2-City.mmdb'),
    'asn_db_path' => env('GEOIP_ASN_DB_PATH', 'storage/app/geoip/GeoLite2-ASN.mmdb'),

    /*
    |--------------------------------------------------------------------------
    | Mode 1: MaxMind Official Download Credentials
    |--------------------------------------------------------------------------
    |
    | Uses HTTP Basic Auth (account_id:license_key) against MaxMind's official
    | download endpoint when both values are provided.
    |
    */

    'maxmind_account_id' => env('MAXMIND_ACCOUNT_ID', ''),
    'maxmind_license_key' => env('MAXMIND_LICENSE_KEY', ''),

    /*
    |--------------------------------------------------------------------------
    | Mode 2: Custom / Keyless Mirror Download URLs
    |--------------------------------------------------------------------------
    |
    | Direct HTTPS URLs pointing to GeoLite2-City / GeoLite2-ASN (.mmdb or
    | .tar.gz archives). Used when MaxMind credentials are not configured or
    | when running `php artisan geoip:update --source=mirror`.
    |
    */

    'city_download_url' => env('GEOIP_CITY_DOWNLOAD_URL', ''),
    'asn_download_url' => env('GEOIP_ASN_DOWNLOAD_URL', ''),

];
