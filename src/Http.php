<?php
declare(strict_types=1);

namespace PowGuard;

/**
 * Odpowiedzi HTTP: strona z zadaniem PoW, strona blokady, JSON, błąd.
 */
final class Http
{
    public static function commonHeaders(): void
    {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
        header('X-Frame-Options: DENY');
    }

    /** Strona z zadaniem PoW (403 – treść chronionej strony nie została wydana). */
    public static function challenge(array $d, array $cfg): void
    {
        $c = $d['challenge'];
        $base = $cfg['base_path'];
        $powConfig = [
            'hostname' => $c['host'],
            'timestamp' => $c['ts'],
            'rand' => $c['rand'],
            'difficulty' => $c['difficulty'],
            'attempt' => $c['attempt'],
            'maxAttempts' => $d['max_attempts'],
            'workers' => $cfg['client_workers'],
            'verifyUrl' => $base . '/verify.php',
            'workerUrl' => asset($base, 'pow/pow-worker.js'),
        ];

        http_response_code(403);
        self::commonHeaders();
        header('Content-Type: text/html; charset=utf-8');
        header('X-Robots-Tag: noindex, nofollow');
        header('X-PoW-Status: challenge');
        self::render('challenge', ['d' => $d, 'cfg' => $cfg, 'base' => $base, 'powConfig' => $powConfig]);
        exit;
    }

    /** Odrzucenie zablokowanego adresu: 403 (nie przeszedł PoW) lub 429 (za dużo żądań). */
    public static function blocked(array $d, array $cfg): void
    {
        http_response_code($d['block_reason'] === Guard::REASON_RATE ? 429 : 403);
        self::commonHeaders();
        header('Content-Type: text/html; charset=utf-8');
        header('Retry-After: ' . max(1, $d['blocked_until'] - $d['now']));
        header('X-Robots-Tag: noindex, nofollow');
        header('X-PoW-Status: blocked');
        header('Connection: close');
        self::render('blocked', ['d' => $d, 'cfg' => $cfg, 'base' => $cfg['base_path']]);
        exit;
    }

    public static function json(int $code, array $data, array $headers = []): void
    {
        http_response_code($code);
        self::commonHeaders();
        header('Content-Type: application/json; charset=utf-8');
        foreach ($headers as $h) {
            header($h);
        }
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    public static function redirect(string $url): void
    {
        self::commonHeaders();
        header('Location: ' . $url, true, 303);
        exit;
    }

    public static function fatal(\Throwable $e): void
    {
        error_log('[powguard] ' . $e);
        if (!headers_sent()) {
            http_response_code(503);
            header('Content-Type: text/plain; charset=utf-8');
            header('Retry-After: 60');
            header('Cache-Control: no-store');
        }
        echo "503 - Usługa chwilowo niedostępna.\n"
            . "Ochrona PoW nie mogła zapisać/odczytać stanu (szczegóły w logu błędów PHP).\n";
        exit;
    }

    public static function render(string $view, array $vars): void
    {
        extract($vars, EXTR_SKIP);
        require __DIR__ . '/views/' . $view . '.php';
    }
}

/**
 * URL zasobu statycznego z htdocs z wersją (?v=czas modyfikacji), żeby po
 * aktualizacji plików przeglądarki nie używały starej kopii z cache.
 */
function asset(string $base, string $path): string
{
    $file = dirname(__DIR__) . '/htdocs/' . ltrim($path, '/');
    $mtime = @filemtime($file);

    return $base . '/' . ltrim($path, '/') . ($mtime !== false ? '?v=' . $mtime : '');
}

/** Escapowanie HTML. */
function e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function fmt_time(int $ts): string
{
    return date('Y-m-d H:i:s', $ts);
}

/** Czas pozostały w czytelnej formie, np. "23 godz. 59 min", "5 min 3 s". */
function fmt_left(int $seconds): string
{
    $seconds = max(0, $seconds);
    $h = intdiv($seconds, 3600);
    $m = intdiv($seconds % 3600, 60);
    $s = $seconds % 60;
    if ($h > 0) {
        return $h . ' godz. ' . $m . ' min';
    }
    if ($m > 0) {
        return $m . ' min ' . $s . ' s';
    }

    return $s . ' s';
}
