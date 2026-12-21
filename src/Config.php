<?php
declare(strict_types=1);

namespace PowGuard;

/**
 * Ładowanie i walidacja konfiguracji.
 *
 * Konfiguracja leży w pliku ../config.php (poza katalogiem htdocs, tak jak
 * settings.php w repozytorium pow-php-wasm-demo). Ścieżkę można nadpisać
 * zmienną środowiskową POWGUARD_CONFIG (używane przez testy).
 */
final class Config
{
    public static function defaults(): array
    {
        $root = dirname(__DIR__);

        return [
            // Katalog z plikami stanu adresów IP i logami (poza katalogiem www!)
            'data_dir' => $root . '/data',

            // Trudność PoW = liczba zer (znaków hex) na początku sha256(sha256(...))
            'difficulty' => 4,

            // Liczba testów (odświeżeń strony z zadaniem PoW), po których adres jest blokowany
            'max_attempts' => 10,
            // Po tylu sekundach bez nowej próby licznik prób zaczyna się od nowa
            'attempt_window' => 3600,
            // Ważność pojedynczego zadania PoW (sekundy)
            'challenge_ttl' => 600,

            // Czas akceptacji adresu po poprawnym rozwiązaniu PoW (sekundy)
            'accept_ttl' => 3600,
            // Czas blokady po 10 nieudanych testach (sekundy)
            'block_ttl' => 3600,

            // Więcej niż tyle żądań w jednej pełnej minucie => ponowny test PoW
            'rate_minute_limit' => 120,
            // Okno (w pełnych minutach) i próg dla długiej blokady
            'rate_window_minutes' => 3,
            'rate_window_limit' => 360,
            // Czas blokady za zbyt częste żądania (sekundy)
            'rate_block_ttl' => 86400,

            // Adresy IPv6 są grupowane po prefiksie (/64 = jedna sieć klienta)
            'ipv6_prefix' => 64,
            // Proxy, którym wolno ufać w nagłówku X-Forwarded-For (IP lub CIDR)
            'trusted_proxies' => [],
            // Adresy zawsze przepuszczane bez testu (IP lub CIDR)
            'allowlist' => [],

            // Nazwa hosta wliczana do hasha PoW; null = nagłówek Host żądania
            'hostname' => null,
            // Ścieżka URL, pod którą jest htdocs ('' gdy htdocs to korzeń serwera)
            'base_path' => '',
            // Maksymalna liczba Web Workerów liczących PoW w przeglądarce
            'client_workers' => 4,
            // Strefa czasowa wyświetlanych dat i logów (null = bez zmian)
            'timezone' => 'Europe/Warsaw',

            // Sprzątanie starych plików: prawdopodobieństwo na żądanie
            'gc_probability' => 0.001,
            // Pliki stanu nieużywane dłużej niż tyle sekund są usuwane
            'state_retention' => 7 * 86400,
            // Logi zdarzeń starsze niż tyle dni są usuwane
            'log_retention_days' => 30,
        ];
    }

    public static function load(?string $file = null): array
    {
        $envFile = getenv('POWGUARD_CONFIG');
        $file = $file ?? ($envFile !== false && $envFile !== '' ? $envFile : dirname(__DIR__) . '/config.php');

        $user = [];
        if (is_file($file)) {
            $user = require $file;
            if (!is_array($user)) {
                throw new \RuntimeException("Plik konfiguracji {$file} musi zwracać tablicę (return [...];).");
            }
        } elseif ($envFile !== false && $envFile !== '') {
            throw new \RuntimeException("Brak pliku konfiguracji wskazanego w POWGUARD_CONFIG: {$file}");
        }

        $unknown = array_diff_key($user, self::defaults());
        if ($unknown !== []) {
            throw new \RuntimeException('Nieznane klucze w konfiguracji: ' . implode(', ', array_keys($unknown)));
        }

        return self::validate(array_replace(self::defaults(), $user));
    }

    public static function validate(array $c): array
    {
        $int = static function (string $key, int $min, int $max) use ($c): void {
            if (!is_int($c[$key]) || $c[$key] < $min || $c[$key] > $max) {
                throw new \RuntimeException("Konfiguracja: '{$key}' musi być liczbą całkowitą z zakresu {$min}..{$max}.");
            }
        };

        // Trudność > 6 nie ma sensu dla solvera WASM z repozytorium (licznik max 9 cyfr).
        $int('difficulty', 1, 6);
        $int('max_attempts', 1, 1000);
        $int('attempt_window', 60, 30 * 86400);
        $int('challenge_ttl', 10, 86400);
        $int('accept_ttl', 1, 30 * 86400);
        $int('block_ttl', 1, 365 * 86400);
        $int('rate_minute_limit', 1, 1000000);
        $int('rate_window_minutes', 1, 60);
        $int('rate_window_limit', 1, 10000000);
        $int('rate_block_ttl', 1, 365 * 86400);
        $int('ipv6_prefix', 16, 128);
        $int('client_workers', 1, 16);
        $int('state_retention', 3600, 365 * 86400);
        $int('log_retention_days', 1, 3650);

        foreach (['trusted_proxies', 'allowlist'] as $key) {
            if (!is_array($c[$key])) {
                throw new \RuntimeException("Konfiguracja: '{$key}' musi być tablicą adresów IP/CIDR.");
            }
            foreach ($c[$key] as $entry) {
                if (!is_string($entry) || !ClientIp::isValidCidr($entry)) {
                    throw new \RuntimeException("Konfiguracja: nieprawidłowy wpis w '{$key}': " . var_export($entry, true));
                }
            }
        }

        if ($c['hostname'] !== null && (!is_string($c['hostname']) || !preg_match('/^[a-z0-9.\-:\[\]]{1,128}$/D', $c['hostname']))) {
            throw new \RuntimeException("Konfiguracja: 'hostname' musi być null albo nazwą hosta (maks. 128 znaków, małe litery).");
        }
        if (!is_string($c['data_dir']) || $c['data_dir'] === '') {
            throw new \RuntimeException("Konfiguracja: 'data_dir' musi być ścieżką do katalogu.");
        }
        if (!is_string($c['base_path']) || ($c['base_path'] !== '' && !preg_match('#^/[A-Za-z0-9._~\-/]*$#D', $c['base_path']))) {
            throw new \RuntimeException("Konfiguracja: 'base_path' musi być pusty albo zaczynać się od '/'.");
        }
        if (!is_int($c['gc_probability']) && !is_float($c['gc_probability'])) {
            throw new \RuntimeException("Konfiguracja: 'gc_probability' musi być liczbą 0..1.");
        }
        if ($c['timezone'] !== null && (!is_string($c['timezone']) || !in_array($c['timezone'], \DateTimeZone::listIdentifiers(), true))) {
            throw new \RuntimeException("Konfiguracja: nieznana strefa czasowa 'timezone'.");
        }

        $c['data_dir'] = rtrim($c['data_dir'], '/\\');
        $c['base_path'] = rtrim($c['base_path'], '/');
        $c['gc_probability'] = max(0.0, min(1.0, (float) $c['gc_probability']));
        // Plik stanu nie może zniknąć, zanim wygaśnie najdłuższa blokada/akceptacja.
        $c['state_retention'] = max(
            $c['state_retention'],
            max($c['rate_block_ttl'], $c['block_ttl'], $c['accept_ttl'], $c['attempt_window']) + 3600
        );

        return $c;
    }
}
