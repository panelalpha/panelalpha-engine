<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    /*
    |--------------------------------------------------------------------------
    | PanelAlpha Migrator plugin release
    |--------------------------------------------------------------------------
    |
    | The release every import installs on its destination: from the WordPress
    | plugin directory at `version`, or, when the directory cannot be reached,
    | the release zip at release_url, refused unless its SHA-256 is sha256. A
    | wp_admin source without the plugin gets it through its own plugin
    | installer, or this zip when that fails. To move to another release, set
    | all three to that release's version, zip URL and checksum.
    |
    */
    'wordpress_migrator' => [
        'version' => env('WORDPRESS_MIGRATOR_VERSION', '1.2.2'),
        'release_url' => env(
            'WORDPRESS_MIGRATOR_RELEASE_URL',
            'https://github.com/panelalpha/panelalpha-migrator/releases/download/v1.2.2/panelalpha-migrator.zip',
        ),
        'sha256' => env(
            'WORDPRESS_MIGRATOR_SHA256',
            '8d010832277aaae317234ff25900fcfa53ef38a030716700c2628d3a93bf4a93',
        ),
    ],

    // Who may redeem a phpMyAdmin SSO token (PmaSso): comma-separated
    // hostnames, addresses or CIDR ranges. `172.16.0.0/12` restores the old
    // "any private address" rule for a topology this default does not fit.
    'phpmyadmin' => [
        'sso_sources' => env('PMA_SSO_SOURCES', 'phpmyadmin-users.shared-hosting.palocal'),
    ],

];
