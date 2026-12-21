<?php
/*
 * Konfiguracja ochrony PoW (poza katalogiem htdocs – jak settings.php w pow-php-wasm-demo).
 * Wszystkie klucze są opcjonalne; brakujące biorą wartości domyślne z src/Config.php.
 * Nieznany klucz (np. literówka) zatrzyma aplikację z czytelnym błędem.
 */
return [
    // Gdzie zapisywać stan adresów IP i logi. Domyślnie katalog data/ obok htdocs/,
    // czyli POZA korzeniem serwera WWW. Musi być zapisywalny przez użytkownika PHP.
    'data_dir' => __DIR__ . '/data',

    // Trudność PoW: liczba zer hex na początku sha256(sha256(...)).
    // 4 => średnio ~65 tys. hashy (ułamek sekundy), 5 => ~1 mln (wartość z repozytorium,
    // kilka sekund), każdy kolejny poziom to 16x więcej pracy.
    'difficulty' => 4,

    // Liczba testów PoW (każde odświeżenie = nowy test), po której adres jest blokowany.
    'max_attempts' => 10,
    'attempt_window' => 3600,     // po godzinie bez prób licznik prób startuje od zera
    'challenge_ttl' => 600,       // ważność pojedynczego zadania [s]

    'accept_ttl' => 3600,         // akceptacja po zaliczonym teście [s] (1 h)
    'block_ttl' => 3600,          // blokada po 10 nieudanych testach [s] (1 h)

    // > 120 żądań w pełnej minucie => ponowny test PoW
    'rate_minute_limit' => 120,
    // >= 360 żądań w ostatnich 3 pełnych minutach => blokada na 24 h
    'rate_window_minutes' => 3,
    'rate_window_limit' => 360,
    'rate_block_ttl' => 86400,

    // IPv6: stan liczony dla całej sieci /64 (bot nie obejdzie blokady zmieniając adres w /64)
    'ipv6_prefix' => 64,

    // Za reverse proxy / load balancerem wpisz jego adres(y), np. ['127.0.0.1', '10.0.0.0/8'],
    // wtedy adres klienta będzie brany z X-Forwarded-For. Bez tego nagłówek jest ignorowany.
    'trusted_proxies' => [],

    // Adresy przepuszczane bez testu i limitów (np. monitoring), IP lub CIDR.
    'allowlist' => [],

    'hostname' => null,           // null = nagłówek Host; ustaw na stałe za proxy, np. 'example.com'
    'base_path' => '',            // '' gdy htdocs jest korzeniem serwera WWW
    'client_workers' => 4,        // maks. liczba wątków (Web Workerów) liczących PoW
    'timezone' => 'Europe/Warsaw',

    'gc_probability' => 0.001,    // szansa na sprzątanie starych plików przy żądaniu
    'state_retention' => 7 * 86400,
    'log_retention_days' => 30,
];
