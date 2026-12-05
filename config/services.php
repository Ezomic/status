<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Bearer token that consumers (e.g. the id portal, ID-13) present to read
    // the machine-readable status endpoint. Unset = endpoint disabled.
    /*
     * How many services monitor:run probes at once. Everything watched shares one
     * droplet and one php-fpm pool, so probing them all simultaneously makes them
     * compete and the contention lands in the recorded response time (STAT-29).
     */
    'monitor' => [
        'concurrency' => env('MONITOR_CONCURRENCY'),

        // Pinged by every healthy monitor:run (STAT-36). Unset = no ping.
        'heartbeat_url' => env('MONITOR_HEARTBEAT_URL'),

        // Receives incident and certificate alerts (STAT-35, STAT-38). Unset = no POST.
        'incident_webhook_url' => env('MONITOR_INCIDENT_WEBHOOK_URL'),

        // host:port pairs that may be probed even though they resolve to a loopback, private
        // or reserved address (STAT-62). Everything else on those ranges is refused.
        'allowed_private_targets' => array_values(array_filter(array_map(
            trim(...),
            explode(',', (string) env('MONITOR_ALLOWED_PRIVATE_TARGETS', '')),
        ))),
    ],

    'status_endpoint' => [
        'token' => env('STATUS_ENDPOINT_TOKEN'),
    ],

    // Bearer token snag presents when it reports a report spike (SNAG-34). Separate from the
    // read token above. Unset = endpoint disabled.
    'spike_signal' => [
        'token' => env('STATUS_SIGNAL_TOKEN'),
    ],

    // The ID client, for the portal switcher. Signing in goes through id-client below.
    'id' => [
        'base_url' => rtrim((string) env('ID_BASE_URL', 'https://id.thijssensoftware.nl'), '/'),
        'client_id' => env('ID_CLIENT_ID'),
        'client_secret' => env('ID_CLIENT_SECRET'),
        'slug' => env('ID_APP_SLUG', 'status'),
        'portal_cache_ttl' => (int) env('ID_PORTAL_TTL', 300),
    ],

    // id-client signs in through ID (STAT-7, STAT-53). It would read THIJSSENSOFTWARE_ID_*
    // on its own; this points it at the ID_* variables status already has. The redirect is
    // left to id-client, because ID only sends back-channel logouts to /auth/sso/callback.
    'thijssensoftware' => [
        'base_url' => rtrim((string) env('ID_BASE_URL', 'https://id.thijssensoftware.nl'), '/'),
        'client_id' => env('ID_CLIENT_ID'),
        'client_secret' => env('ID_CLIENT_SECRET'),
    ],

];
