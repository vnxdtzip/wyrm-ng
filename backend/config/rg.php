<?php

/*
|--------------------------------------------------------------------------
| Wyrm-ng
|--------------------------------------------------------------------------
|
| Settings specific to this platform. See docs/ARCHITECTURE.md and
| docs/DEVICE-API.md in the repository root.
|
*/

return [

    'devices' => [
        // Fleet enrollment key(s). The firmware carries one (RG_ENROLL_KEY at
        // build time) and uses it to enroll on its own the first time it boots:
        // no pre-registration, the device just shows up in the panel. Keys
        // shorter than 32 characters are ignored. Several keys, comma-separated,
        // allow rotating the key while older firmware is still in the field.
        // Empty = automatic enrollment disabled.
        'enroll_keys' => array_values(array_filter(
            array_map('trim', explode(',', (string) env('RG_DEVICE_ENROLL_KEY', ''))),
            fn (string $key) => strlen($key) >= 32,
        )),

        // Heartbeat interval suggested to newly enrolled agents (seconds, 10..600).
        'heartbeat_interval' => (int) env('RG_HEARTBEAT_INTERVAL', 30),

        // An ONLINE device becomes OFFLINE after missing this many heartbeats.
        'offline_after_missed_heartbeats' => (int) env('RG_OFFLINE_AFTER_MISSED', 3),

        // Default number of simultaneous proxy sessions a device may serve (Phase 5).
        'default_max_sessions' => (int) env('RG_DEVICE_MAX_SESSIONS', 8),
    ],

    'proxy' => [
        // Usernames: prefix + random lowercase letters/digits (unique).
        'username_prefix' => 'rg_',
        'username_random_length' => (int) env('RG_PROXY_USERNAME_LENGTH', 10),

        // Passwords: CSPRNG, alphanumeric by default (symbols break proxy URLs).
        'password_length' => (int) env('RG_PROXY_PASSWORD_LENGTH', 24),
        'password_min_length' => 16,
        'password_max_length' => 64,
        // Optional symbols: URL "unreserved" characters, which need no escaping
        // in user:pass@host proxy URLs nor quoting in most shells.
        'password_symbols' => '-_.~',

        // bcrypt cost of proxy passwords. They are long CSPRNG strings, so the
        // cost does not protect them; it only adds latency to each gateway login.
        'bcrypt_rounds' => (int) env('RG_PROXY_BCRYPT_ROUNDS', 10),

        // Data package presets offered by the panel (bytes, upload + download).
        // Accounts have no time validity: they end when the package is used up.
        'data_presets' => [1024 ** 3, 5 * 1024 ** 3, 10 * 1024 ** 3, 20 * 1024 ** 3, 50 * 1024 ** 3, 100 * 1024 ** 3],

        // Destination ports when an account has no explicit policy, and ports that
        // are always refused (SMTP, to keep residences off spam lists).
        'default_ports' => [80, 443],
        'blocked_ports' => [25, 465, 587],
    ],

    'gateway' => [
        // How revocations reach the gateway immediately (spec §9):
        //   redis — PUBLISH on the control channel (production, Docker)
        //   log   — written to the application log (local development)
        //   null  — discarded
        'control_driver' => env('RG_GATEWAY_CONTROL', 'log'),
        'control_channel' => 'rg:gateway:control',

        // Shown to operators in connection examples. The gateway itself is Phase 5.
        'public_host' => env('RG_GATEWAY_PUBLIC_HOST', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST)),

        // Clients can reach the gateway three ways, all sharing one account:
        //  - the request-forwarding API (POST /v1/fetch), a single HTTP endpoint
        //    that can sit behind a CDN/Cloudflare for DDoS protection;
        //  - a classic HTTP/HTTPS (CONNECT) forward proxy;
        //  - a SOCKS5 proxy.
        // These ports/URL are shown to operators in the panel's connection
        // examples. fetch_url is the full base URL; when empty the panel falls
        // back to host:fetch_port.
        'fetch_url' => env('RG_GATEWAY_FETCH_URL', ''),
        'fetch_port' => (int) env('RG_GATEWAY_FETCH_PORT', 8090),
        'http_port' => (int) env('RG_GATEWAY_HTTP_PORT', 8443),
        'socks_port' => (int) env('RG_GATEWAY_SOCKS_PORT', 1080),
    ],

    // Self-service client portal (/app).
    'client' => [
        // Bounds, in GB, for the data allowance a client may request for a proxy.
        'min_gb' => (int) env('RG_CLIENT_MIN_GB', 5),
        'max_gb' => (int) env('RG_CLIENT_MAX_GB', 2000),
    ],

    'geoip' => [
        // Paths to MaxMind GeoLite2/GeoIP2 databases (.mmdb). Optional: without
        // them, devices are stored without approximate location.
        'city_database' => env('RG_GEOIP_CITY_DB'),
        'asn_database' => env('RG_GEOIP_ASN_DB'),
        'locales' => ['pt-BR', 'en'],

        // When no offline database above is present, look IPs up through a free,
        // no-signup, no-rate-limit HTTP service. Queried only when a device's
        // public IP changes, and cached per IP, so the service is hit rarely.
        // The IP is sent to a third party (unlike the offline databases). Set
        // the URL empty to disable (locations are then left blank). {ip} is
        // replaced with the address. The default (wp-statistics geo) returns
        // country_code/region/city/latitude/longitude but NO ASN/organisation,
        // so the operator column stays blank with it.
        'api_url' => env('RG_GEOIP_API_URL', 'https://geo.wp-statistics.com/{ip}?format=json'),
        'api_timeout' => (int) env('RG_GEOIP_API_TIMEOUT', 5),
        'cache_ttl' => (int) env('RG_GEOIP_CACHE_TTL', 86400),
    ],

];
