<?php
declare(strict_types=1);

/*
 * PowGuard – ochrona stron PHP testem Proof-of-Work (na bazie pow-php-wasm-demo).
 *
 * Użycie na dowolnej stronie w htdocs (na samej górze pliku):
 *
 *     require __DIR__ . '/../src/bootstrap.php';
 *     $pow = powguard_protect();   // wraca tylko, gdy adres IP jest zaakceptowany
 *
 * Gdy adres nie jest zaakceptowany, powguard_protect() sam wysyła stronę z testem
 * PoW albo stronę blokady i kończy skrypt.
 */

require_once __DIR__ . '/Config.php';
require_once __DIR__ . '/ClientIp.php';
require_once __DIR__ . '/Store.php';
require_once __DIR__ . '/Logger.php';
require_once __DIR__ . '/Guard.php';
require_once __DIR__ . '/Http.php';

use PowGuard\ClientIp;
use PowGuard\Config;
use PowGuard\Guard;
use PowGuard\Http;
use PowGuard\Logger;
use PowGuard\Store;

function powguard_config(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $cfg = Config::load();
        if ($cfg['timezone'] !== null) {
            date_default_timezone_set($cfg['timezone']);
        }
    }

    return $cfg;
}

function powguard(): Guard
{
    static $guard = null;
    if ($guard === null) {
        $cfg = powguard_config();
        $guard = new Guard($cfg, new Store($cfg['data_dir']), new Logger($cfg['data_dir'] . '/logs'));

        if (PHP_SAPI !== 'cli' && $cfg['gc_probability'] > 0 && mt_rand() / mt_getrandmax() < $cfg['gc_probability']) {
            register_shutdown_function(static function () use ($guard): void {
                $guard->gc();
            });
        }
    }

    return $guard;
}

/** @return array{0: string, 1: string} [adres IP klienta, klucz stanu] */
function powguard_client(): array
{
    $cfg = powguard_config();
    $ip = ClientIp::detect($_SERVER, $cfg['trusted_proxies']);

    return [$ip, ClientIp::key($ip, $cfg['ipv6_prefix'])];
}

/** Nazwa hosta wliczana do hasha (jak $_SERVER['HTTP_HOST'] w repozytorium, ale oczyszczona). */
function powguard_host(): string
{
    $cfg = powguard_config();
    if ($cfg['hostname'] !== null) {
        return $cfg['hostname'];
    }
    foreach (['HTTP_HOST', 'SERVER_NAME'] as $var) {
        $host = strtolower((string) ($_SERVER[$var] ?? ''));
        // Solver C/WASM przyjmuje maks. 128 znaków hosta.
        if (preg_match('/^[a-z0-9.\-:\[\]]{1,128}$/D', $host)) {
            return $host;
        }
    }

    return 'localhost';
}

function powguard_allowlisted_result(string $ip, string $key): array
{
    $cfg = powguard_config();

    return [
        'status' => Guard::STATUS_ALLOW, 'key' => $key, 'ip' => $ip, 'now' => time(),
        'accepted_until' => 0, 'blocked_until' => 0, 'block_reason' => null,
        'attempts' => 0, 'max_attempts' => $cfg['max_attempts'],
        'minute_hits' => 0, 'minute_limit' => $cfg['rate_minute_limit'],
        'window_hits' => 0, 'window_limit' => $cfg['rate_window_limit'],
        'window_minutes' => $cfg['rate_window_minutes'], 'allowlisted' => true,
    ];
}

/**
 * Ochrona strony. Zwraca informacje o kliencie, jeśli może zobaczyć treść;
 * w przeciwnym razie wysyła test PoW / stronę blokady i kończy skrypt.
 */
function powguard_protect(): array
{
    try {
        $cfg = powguard_config();
        [$ip, $key] = powguard_client();
        if (ClientIp::matchesAny($ip, $cfg['allowlist'])) {
            Http::commonHeaders();
            header('X-PoW-Status: allowlisted');

            return powguard_allowlisted_result($ip, $key);
        }
        $d = powguard()->handlePage($key, $ip, powguard_host());
    } catch (\Throwable $e) {
        Http::fatal($e);
    }

    if ($d['status'] === Guard::STATUS_BLOCKED) {
        Http::blocked($d, $cfg);
    }
    if ($d['status'] === Guard::STATUS_CHALLENGE) {
        Http::challenge($d, $cfg);
    }

    Http::commonHeaders();
    header('X-PoW-Status: accepted');

    return $d;
}

/** Endpoint POST przyjmujący rozwiązanie PoW (htdocs/verify.php). */
function powguard_handle_verify(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        Http::json(405, ['ok' => false, 'error' => 'method_not_allowed', 'message' => 'Dozwolona tylko metoda POST.'], ['Allow: POST']);
    }

    try {
        $cfg = powguard_config();
        [$ip, $key] = powguard_client();
        if (ClientIp::matchesAny($ip, $cfg['allowlist'])) {
            Http::json(200, ['ok' => true, 'error' => null, 'message' => 'Adres na liście dozwolonych.']);
        }
        $rand = $_POST['rand'] ?? '';
        $counter = $_POST['counter'] ?? '';
        $d = powguard()->handleVerify($key, $ip, is_string($rand) ? $rand : '', is_string($counter) ? $counter : '');
    } catch (\Throwable $e) {
        Http::fatal($e);
    }

    $left = $d['max_attempts'] - $d['attempts'];
    switch ($d['error']) {
        case null:
            $code = 200;
            $msg = 'Rozwiązanie przyjęte. Adres IP zaakceptowany do ' . PowGuard\fmt_time($d['accepted_until']) . '.';
            break;
        case 'blocked':
            $code = $d['block_reason'] === Guard::REASON_RATE ? 429 : 403;
            $msg = 'Adres IP jest zablokowany do ' . PowGuard\fmt_time($d['blocked_until']) . '.';
            break;
        case 'invalid_solution':
            $code = 403;
            $msg = 'Nieprawidłowe rozwiązanie PoW. Pozostało prób: ' . $left . '.';
            break;
        case 'unknown_challenge':
            $code = 400;
            $msg = 'Zadanie wygasło albo zostało już wykorzystane. Odśwież stronę, aby dostać nowe (to kolejna próba).';
            break;
        default:
            $code = 400;
            $msg = 'Nieprawidłowe dane żądania.';
    }

    $headers = $d['error'] === 'blocked' ? ['Retry-After: ' . max(1, $d['blocked_until'] - $d['now'])] : [];
    Http::json($code, [
        'ok' => $d['ok'],
        'error' => $d['error'],
        'message' => $msg,
        'accepted_until' => $d['accepted_until'],
        'blocked_until' => $d['blocked_until'],
        'attempts' => $d['attempts'],
        'max_attempts' => $d['max_attempts'],
    ], $headers);
}

/** Cofnięcie akceptacji (htdocs/require-new-pow.php), tylko POST. */
function powguard_handle_revoke(): void
{
    $cfg = powguard_config();
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        Http::redirect($cfg['base_path'] . '/');
    }

    try {
        [$ip, $key] = powguard_client();
        $d = ClientIp::matchesAny($ip, $cfg['allowlist']) ? null : powguard()->revoke($key, $ip);
    } catch (\Throwable $e) {
        Http::fatal($e);
    }

    if ($d !== null && $d['status'] === Guard::STATUS_BLOCKED) {
        Http::blocked($d, $cfg);
    }
    Http::redirect($cfg['base_path'] . '/');
}
