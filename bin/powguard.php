<?php
declare(strict_types=1);

/*
 * Narzędzie administracyjne (tylko CLI):
 *
 *   php bin/powguard.php list            lista zapisanych adresów i ich status
 *   php bin/powguard.php show <ip>       pełny stan adresu (JSON)
 *   php bin/powguard.php unblock <ip>    usuwa stan adresu (odblokowanie / reset prób)
 *   php bin/powguard.php log [n]         ostatnie n zdarzeń (domyślnie 30)
 *   php bin/powguard.php gc              usuwa stare pliki stanu i logi
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../src/bootstrap.php';

use PowGuard\ClientIp;
use PowGuard\Guard;
use function PowGuard\fmt_left;
use function PowGuard\fmt_time;

function usage(): int
{
    fwrite(STDERR, "Użycie: php bin/powguard.php list | show <ip> | unblock <ip> | log [n] | gc\n");

    return 2;
}

function key_from_arg(string $arg): ?string
{
    $cfg = powguard_config();
    if (strpos($arg, '/') !== false) {
        [$addr, $bits] = explode('/', $arg, 2);
        $ip = ClientIp::normalize($addr);

        return $ip !== null && preg_match('/^[0-9]{1,3}$/D', $bits) === 1 ? ClientIp::key($ip, (int) $bits) : null;
    }
    $ip = ClientIp::normalize($arg);

    return $ip === null ? null : ClientIp::key($ip, $cfg['ipv6_prefix']);
}

function status_line(Guard $guard, array $s, int $now): string
{
    if (($s['blocked_until'] ?? 0) > $now) {
        $label = ($s['block_reason'] ?? '') === Guard::REASON_RATE ? 'ZABLOKOWANY (limit żądań)' : 'ZABLOKOWANY (bot – PoW)';

        return sprintf('%s do %s (jeszcze %s)', $label, fmt_time($s['blocked_until']), fmt_left($s['blocked_until'] - $now));
    }
    if (($s['accepted_until'] ?? 0) > $now) {
        return sprintf('ZAAKCEPTOWANY do %s (jeszcze %s)', fmt_time($s['accepted_until']), fmt_left($s['accepted_until'] - $now));
    }
    $attempts = (int) ($s['attempts'] ?? 0);
    $fresh = $attempts > 0 && $now - (int) ($s['last_attempt'] ?? 0) < $guard->config()['attempt_window'];

    return $fresh ? sprintf('TESTOWANY (próba %d/%d)', $attempts, $guard->config()['max_attempts']) : 'brak aktywnego stanu';
}

$cmd = $argv[1] ?? '';
$guard = powguard();
$now = $guard->now();

switch ($cmd) {
    case 'list':
        $all = $guard->store()->all();
        if ($all === []) {
            echo "Brak zapisanych adresów IP.\n";
            exit(0);
        }
        printf("%-28s %-7s %-7s %-19s %s\n", 'ADRES / SIEĆ', 'ŻĄDAŃ', 'ZALICZ', 'OSTATNIO', 'STATUS');
        foreach ($all as $key => $s) {
            printf(
                "%-28s %-7d %-7s %-19s %s\n",
                $key,
                $s['hits_total'] ?? 0,
                ($s['passed_total'] ?? 0) . '/' . ($s['blocks_total'] ?? 0),
                fmt_time((int) ($s['last_seen'] ?? 0)),
                status_line($guard, $s, $now)
            );
        }
        echo "\nZALICZ = liczba zaliczonych testów / liczba blokad. Pliki: " . powguard_config()['data_dir'] . "/ips/\n";
        exit(0);

    case 'show':
        $key = key_from_arg($argv[2] ?? '');
        if ($key === null) {
            exit(usage());
        }
        $d = $guard->describe($key);
        if ($d === null) {
            echo "Brak stanu dla {$key}.\n";
            exit(1);
        }
        echo status_line($guard, $d['state'], $now), "\n";
        echo json_encode($d['state'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
        exit(0);

    case 'unblock':
    case 'reset':
        $key = key_from_arg($argv[2] ?? '');
        if ($key === null) {
            exit(usage());
        }
        if ($guard->store()->delete($key)) {
            $guard->logger()->log($now, $key, '-', 'unblock', 'state removed by admin (CLI)');
            echo "Usunięto stan {$key} – adres zostanie ponownie przetestowany.\n";
            exit(0);
        }
        echo "Brak stanu dla {$key}.\n";
        exit(1);

    case 'log':
        $n = max(1, (int) ($argv[2] ?? 30));
        foreach ($guard->logger()->tail($n) as $line) {
            echo $line, "\n";
        }
        exit(0);

    case 'gc':
        $r = $guard->gc();
        echo "Usunięto plików stanu: {$r['states']}, plików logu: {$r['logs']}.\n";
        exit(0);

    default:
        exit(usage());
}
