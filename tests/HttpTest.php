<?php
declare(strict_types=1);

/*
 * Test integracyjny przez HTTP: uruchamia `php -S` na htdocs z tymczasową
 * konfiguracją (osobny katalog danych) i sprawdza pełne scenariusze.
 * Różnych klientów symulujemy, wiążąc curl do adresów 127.0.0.x
 * (cała sieć 127.0.0.0/8 to loopback, serwer widzi je jako REMOTE_ADDR).
 *
 *   php tests/HttpTest.php
 */

require_once __DIR__ . '/lib.php';

$ROOT = dirname(__DIR__);
$TMP = tmp_dir('powguard-http');
$DATA = $TMP . '/data';
$CONFIG = $TMP . '/config.php';
file_put_contents($CONFIG, '<?php return ' . var_export([
    'data_dir' => $DATA,
    'difficulty' => 3,          // szybkie rozwiązywanie w PHP na potrzeby testu
    'allowlist' => ['127.0.0.99'],
    'gc_probability' => 0,
], true) . ';');

// wolny port
$sock = stream_socket_server('tcp://127.0.0.1:0');
$PORT = (int) substr((string) stream_socket_get_name($sock, false), strrpos((string) stream_socket_get_name($sock, false), ':') + 1);
fclose($sock);
$BASE = "http://127.0.0.1:{$PORT}";

$env = ['POWGUARD_CONFIG' => $CONFIG, 'PHP_CLI_SERVER_WORKERS' => '4', 'PATH' => getenv('PATH') ?: '/usr/bin:/bin'];
$server = proc_open(
    [PHP_BINARY, '-S', "127.0.0.1:{$PORT}", '-t', $ROOT . '/htdocs'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', $TMP . '/server.log', 'a'], 2 => ['file', $TMP . '/server.log', 'a']],
    $pipes,
    $ROOT,
    $env
);
$up = false;
for ($i = 0; $i < 100 && !$up; $i++) {
    usleep(50000);
    $fp = @fsockopen('127.0.0.1', $PORT, $errno, $errstr, 0.2);
    if ($fp) {
        fclose($fp);
        $up = true;
    }
}

function stop_server($server): void
{
    $st = proc_get_status($server);
    if ($st['running']) {
        exec('pkill -TERM -P ' . (int) $st['pid'] . ' 2>/dev/null');
        proc_terminate($server);
    }
    proc_close($server);
}

function req(string $method, string $path, array $opt = []): array
{
    global $BASE;
    $ch = curl_init($BASE . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_INTERFACE => $opt['ip'] ?? '127.0.0.1',
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => $opt['headers'] ?? [],
    ]);
    if (isset($opt['post'])) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($opt['post']) ? http_build_query($opt['post']) : $opt['post']);
    }
    $raw = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $hs = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $headers = [];
    foreach (explode("\r\n", substr($raw, 0, $hs)) as $line) {
        if (strpos($line, ':') !== false) {
            [$k, $v] = explode(':', $line, 2);
            $headers[strtolower(trim($k))] = trim($v);
        }
    }
    $body = substr($raw, $hs);

    return ['code' => $code, 'h' => $headers, 'body' => $body, 'json' => json_decode($body, true)];
}

function pow_config(array $res): ?array
{
    return preg_match('#<script type="application/json" id="pow-config">(.*?)</script>#s', $res['body'], $m)
        ? json_decode($m[1], true) : null;
}

/** Rozwiązuje zadanie z odpowiedzi (jak przeglądarka) i wysyła do verify.php. */
function solve_and_verify(array $res, string $ip): array
{
    $c = pow_config($res);
    $counter = pow_solve(['host' => $c['hostname'], 'ts' => $c['timestamp'], 'rand' => $c['rand'], 'difficulty' => $c['difficulty']]);

    return req('POST', '/verify.php', ['ip' => $ip, 'post' => ['rand' => $c['rand'], 'counter' => $counter]]);
}

function state(string $ip): ?array
{
    global $DATA;
    $f = $DATA . '/ips/' . $ip . '.json';

    return is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
}

function cli(string $args): string
{
    global $CONFIG, $ROOT;

    return (string) shell_exec('POWGUARD_CONFIG=' . escapeshellarg($CONFIG) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($ROOT . '/bin/powguard.php') . ' ' . $args . ' 2>&1');
}

function log_has(string $ip, string $event): bool
{
    global $DATA;
    foreach (glob($DATA . '/logs/*.log') ?: [] as $f) {
        foreach (file($f) as $line) {
            $c = explode("\t", rtrim($line));
            if (($c[2] ?? '') === $ip && ($c[3] ?? '') === $event) {
                return true;
            }
        }
    }

    return false;
}

/** Czeka, aż do końca bieżącej minuty zostanie co najmniej $need sekund. */
function ensure_minute_left(int $need): void
{
    $sec = (int) date('s');
    if (60 - $sec < $need) {
        $wait = 60 - $sec;
        echo "  (czekam {$wait} s na początek nowej minuty)\n";
        sleep($wait);
        usleep(200000);
    }
}

try {
    T::ok($up, "serwer php -S wystartował na porcie {$PORT}");
    if (!$up) {
        throw new RuntimeException('Serwer nie wystartował: ' . @file_get_contents($TMP . '/server.log'));
    }

    // ------------------------------------------------------------------
    T::section('Człowiek: test PoW => strona główna');
    $ip = '127.0.0.11';
    $r = req('GET', '/', ['ip' => $ip]);
    T::eq(403, $r['code'], 'pierwsze wejście: HTTP 403 (treść nie wydana)');
    T::eq('challenge', $r['h']['x-pow-status'] ?? null, 'X-PoW-Status: challenge');
    T::ok(strpos($r['h']['cache-control'] ?? '', 'no-store') !== false, 'Cache-Control: no-store');
    $c = pow_config($r);
    T::ok(is_array($c), 'strona zawiera parametry zadania (pow-config)');
    T::eq("127.0.0.1:{$PORT}", $c['hostname'] ?? null, 'hostname = nagłówek Host');
    T::eq(1, $c['attempt'] ?? null, 'próba 1');
    T::ok(strpos($r['body'], 'pow-client.js') !== false && strpos($r['body'], 'sha256.js') !== false, 'strona ładuje sha256.js i pow-client.js');
    T::ok(strpos($r['body'], 'Strona główna') === false, 'treść strony głównej NIE jest wysłana');
    $wrong = req('POST', '/verify.php', ['ip' => $ip, 'post' => ['rand' => $c['rand'], 'counter' => pow_wrong(['host' => $c['hostname'], 'ts' => $c['timestamp'], 'rand' => $c['rand'], 'difficulty' => $c['difficulty']])]]);
    T::eq(403, $wrong['code'], 'błędne rozwiązanie: HTTP 403');
    T::eq('invalid_solution', $wrong['json']['error'] ?? null, 'JSON error = invalid_solution');
    T::eq('application/json; charset=utf-8', $wrong['h']['content-type'] ?? null, 'Content-Type JSON');
    $r = req('GET', '/', ['ip' => $ip]);
    T::eq(2, pow_config($r)['attempt'] ?? null, 'odświeżenie: próba 2');
    $v = solve_and_verify($r, $ip);
    T::eq(200, $v['code'], 'poprawne rozwiązanie: HTTP 200');
    T::ok(($v['json']['ok'] ?? false) === true, 'JSON ok = true');
    T::ok(abs(($v['json']['accepted_until'] ?? 0) - (time() + 3600)) <= 2, 'akceptacja na 1 h');
    $r = req('GET', '/', ['ip' => $ip]);
    T::eq(200, $r['code'], 'strona główna: HTTP 200');
    T::eq('accepted', $r['h']['x-pow-status'] ?? null, 'X-PoW-Status: accepted');
    T::ok(strpos($r['body'], '<h1>Strona główna</h1>') !== false && strpos($r['body'], $ip) !== false, 'treść strony głównej z adresem IP');

    // ------------------------------------------------------------------
    T::section('Pliki statyczne i katalogi poza htdocs');
    $r = req('GET', '/pow/pow_wasm.wasm');
    T::ok($r['code'] === 200 && strpos($r['h']['content-type'] ?? '', 'application/wasm') === 0, 'pow_wasm.wasm: 200, application/wasm');
    T::eq(hash_file('sha256', $ROOT . '/htdocs/pow/pow_wasm.wasm'), hash('sha256', $r['body']), 'serwowany WASM = plik z repozytorium');
    foreach (['/pow/pow_wasm.js', '/pow/pow-worker.js', '/pow/pow-client.js', '/pow/sha256.js', '/assets/style.css'] as $p) {
        T::eq(200, req('GET', $p)['code'], "GET {$p} => 200");
    }
    foreach (['/config.php', '/data/ips/127.0.0.11.json', '/../data/ips/127.0.0.11.json', '/src/Guard.php', '/bin/powguard.php'] as $p) {
        $code = req('GET', $p)['code'];
        T::ok($code === 404 || $code === 403 || ($code === 400), "GET {$p} => niedostępne ({$code})");
    }
    T::ok(is_file($DATA . '/ips/127.0.0.11.json'), 'plik stanu IP zapisany poza htdocs: ' . $DATA . '/ips/127.0.0.11.json');

    // ------------------------------------------------------------------
    T::section('verify.php: metoda i złe dane');
    $r = req('GET', '/verify.php', ['ip' => '127.0.0.20']);
    T::eq(405, $r['code'], 'GET verify.php => 405');
    T::eq('POST', $r['h']['allow'] ?? null, 'nagłówek Allow: POST');
    $r = req('POST', '/verify.php', ['ip' => '127.0.0.20', 'post' => 'rand[]=x&counter[]=1']);
    T::eq(400, $r['code'], 'tablice zamiast tekstu => 400 (bez błędów PHP)');
    $r = req('POST', '/verify.php', ['ip' => '127.0.0.20', 'post' => ['rand' => str_repeat('a', 20), 'counter' => '1']]);
    T::eq('unknown_challenge', $r['json']['error'] ?? null, 'nieznane zadanie => unknown_challenge');

    // ------------------------------------------------------------------
    T::section('Bot bez JS: 10 odświeżeń => blokada 1 h (403)');
    $ip = '127.0.0.12';
    $seen = [];
    $lastWarn = [];
    for ($i = 1; $i <= 10; $i++) {
        $r = req('GET', '/', ['ip' => $ip]);
        $seen[] = $r['code'] . ':' . (pow_config($r)['attempt'] ?? '-');
        $lastWarn[$i] = strpos($r['body'], 'To ostatnia próba') !== false;
    }
    T::eq(array_map(static fn ($n) => "403:{$n}", range(1, 10)), $seen, '10 odświeżeń = 10 testów (próby 1..10)');
    T::ok(!$lastWarn[9] && $lastWarn[10], 'ostrzeżenie "To ostatnia próba" tylko przy 10. teście');
    $r = req('GET', '/', ['ip' => $ip]);
    T::eq(403, $r['code'], '11. odświeżenie: HTTP 403');
    T::eq('blocked', $r['h']['x-pow-status'] ?? null, 'X-PoW-Status: blocked');
    T::ok((int) ($r['h']['retry-after'] ?? 0) >= 3595 && (int) $r['h']['retry-after'] <= 3600, 'Retry-After ≈ 3600 s (' . ($r['h']['retry-after'] ?? '?') . ')');
    T::ok(strpos($r['body'], 'Dostęp zablokowany') !== false, 'strona blokady');
    T::eq('pow', state($ip)['block_reason'] ?? null, 'stan w pliku: block_reason = pow');
    T::ok(log_has($ip, 'block_pow'), 'log: block_pow');
    $v = req('POST', '/verify.php', ['ip' => $ip, 'post' => ['rand' => str_repeat('a', 20), 'counter' => '1']]);
    T::ok($v['code'] === 403 && ($v['json']['error'] ?? '') === 'blocked', 'verify.php też odrzuca zablokowany adres');
    T::eq(403, req('POST', '/require-new-pow.php', ['ip' => $ip])['code'], 'require-new-pow.php też odrzuca');

    // ------------------------------------------------------------------
    T::section('Wymuszenie ponownego testu (require-new-pow.php)');
    $ip = '127.0.0.13';
    solve_and_verify(req('GET', '/', ['ip' => $ip]), $ip);
    T::eq(200, req('GET', '/', ['ip' => $ip])['code'], 'zaakceptowany');
    $r = req('GET', '/require-new-pow.php', ['ip' => $ip]);
    T::eq(303, $r['code'], 'GET require-new-pow.php => 303 (bez zmian)');
    T::eq(200, req('GET', '/', ['ip' => $ip])['code'], 'GET nie cofa akceptacji');
    $r = req('POST', '/require-new-pow.php', ['ip' => $ip]);
    T::ok($r['code'] === 303 && ($r['h']['location'] ?? '') === '/', 'POST => 303 Location: /');
    $r = req('GET', '/', ['ip' => $ip]);
    T::ok($r['code'] === 403 && (pow_config($r)['attempt'] ?? 0) === 1, 'po POST: znowu test PoW (próba 1)');

    // ------------------------------------------------------------------
    T::section('> 120 żądań / pełną minutę => ponowny test; >= 360 / 3 min => 429 na 24 h');
    $ip = '127.0.0.14';
    ensure_minute_left(25);
    solve_and_verify(req('GET', '/', ['ip' => $ip]), $ip);
    $minute = intdiv(time(), 60);
    $already = (int) (state($ip)['minutes'][$minute] ?? 0);
    $codes = [];
    for ($i = $already; $i < 120; $i++) {
        $codes[] = req('GET', '/', ['ip' => $ip])['code'];
    }
    T::eq(intdiv(time(), 60), $minute, 'cała seria w tej samej pełnej minucie');
    T::eq([200], array_values(array_unique($codes)), 'żądania do 120. w minucie: wszystkie 200 (' . count($codes) . ' + ' . $already . ' wcześniejszych)');
    $r = req('GET', '/', ['ip' => $ip]);
    T::ok($r['code'] === 403 && ($r['h']['x-pow-status'] ?? '') === 'challenge', '121. żądanie w minucie => ponowny test PoW');
    T::eq(1, pow_config($r)['attempt'] ?? null, 'ponowny test od próby 1');
    T::ok(log_has($ip, 'retest'), 'log: retest');
    $v = solve_and_verify($r, $ip);
    T::eq(200, $v['code'], 'ponowny test zaliczony');
    $first = null;
    $n = 0;
    while ($n < 400) {
        $n++;
        $code = req('GET', '/', ['ip' => $ip])['code'];
        if ($code !== 200) {
            $first = $code;
            break;
        }
    }
    $s = state($ip);
    T::eq(429, $first, "dalsze żądania wpuszczane aż do zablokowania 429 (po {$n} kolejnych)");
    T::eq(360, array_sum($s['minutes'] ?? []), 'blokada dokładnie przy 360. żądaniu w oknie 3 pełnych minut');
    T::eq('rate', $s['block_reason'] ?? null, 'stan: block_reason = rate');
    $r = req('GET', '/', ['ip' => $ip]);
    T::ok((int) ($r['h']['retry-after'] ?? 0) >= 86395, 'Retry-After ≈ 86400 s (' . ($r['h']['retry-after'] ?? '?') . ')');
    T::ok(strpos($r['body'], 'Zbyt wiele żądań') !== false, 'strona blokady (limit żądań)');
    T::ok(log_has($ip, 'block_rate'), 'log: block_rate');

    // ------------------------------------------------------------------
    T::section('Bot dobijający się mimo blokady 1 h => 429 na 24 h');
    $ip = '127.0.0.15';
    ensure_minute_left(10);
    $codes = [];
    for ($i = 1; $i <= 360; $i++) {
        $codes[$i] = req('GET', '/', ['ip' => $ip])['code'];
    }
    T::eq(403, $codes[11], '11. żądanie: 403 (blokada 1 h)');
    T::eq(403, $codes[359], '359. żądanie: nadal 403');
    T::eq(429, $codes[360], '360. żądanie: 429 (eskalacja do 24 h)');
    T::ok(abs((state($ip)['blocked_until'] ?? 0) - (time() + 86400)) <= 3, 'blocked_until ≈ teraz + 24 h');

    // ------------------------------------------------------------------
    T::section('Równoległe żądania przez HTTP (4 workery php -S, curl_multi)');
    $ip = '127.0.0.17';
    $mh = curl_multi_init();
    $handles = [];
    for ($i = 0; $i < 60; $i++) {
        $ch = curl_init($BASE . '/');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_INTERFACE => $ip, CURLOPT_TIMEOUT => 20]);
        curl_multi_add_handle($mh, $ch);
        $handles[] = $ch;
    }
    do {
        $st = curl_multi_exec($mh, $running);
        if ($running) {
            curl_multi_select($mh, 1.0);
        }
    } while ($running && $st === CURLM_OK);
    $codes = [];
    foreach ($handles as $ch) {
        $codes[] = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_multi_remove_handle($mh, $ch);
    }
    curl_multi_close($mh);
    $s = state($ip);
    T::eq(60, $s['hits_total'] ?? null, '60 równoległych żądań => hits_total = 60 (brak zgubionych zapisów)');
    T::eq(60, count(array_filter($codes, static fn ($c) => $c === 403)), 'wszystkie 60 odpowiedzi to 403 (10 testów + blokada)');
    T::eq('pow', $s['block_reason'] ?? null, 'dokładnie 10 testów, potem blokada (pow)');

    // ------------------------------------------------------------------
    T::section('X-Forwarded-For nie pozwala podszyć się pod inny adres');
    $ip = '127.0.0.16';
    req('GET', '/', ['ip' => $ip, 'headers' => ['X-Forwarded-For: 9.9.9.9']]);
    T::ok(state($ip) !== null && state('9.9.9.9') === null, 'stan zapisany dla prawdziwego adresu 127.0.0.16, nie 9.9.9.9');

    // ------------------------------------------------------------------
    T::section('Allowlist');
    $r = req('GET', '/', ['ip' => '127.0.0.99']);
    T::eq(200, $r['code'], 'adres z allowlist: 200 bez testu');
    T::eq('allowlisted', $r['h']['x-pow-status'] ?? null, 'X-PoW-Status: allowlisted');
    T::ok(state('127.0.0.99') === null, 'brak pliku stanu dla allowlisty');

    // ------------------------------------------------------------------
    T::section('Narzędzie CLI bin/powguard.php');
    $out = cli('list');
    T::ok((bool) preg_match('/^127\.0\.0\.12\s.*ZABLOKOWANY \(bot/m', $out), 'list: 127.0.0.12 zablokowany jako bot');
    T::ok((bool) preg_match('/^127\.0\.0\.14\s.*ZABLOKOWANY \(limit/m', $out), 'list: 127.0.0.14 zablokowany za limit');
    T::ok((bool) preg_match('/^127\.0\.0\.11\s.*ZAAKCEPTOWANY/m', $out), 'list: 127.0.0.11 zaakceptowany');
    T::ok(strpos(cli('show 127.0.0.11'), '"accepted_until"') !== false, 'show: JSON stanu');
    T::ok(strpos(cli('unblock 127.0.0.12'), 'Usunięto') !== false, 'unblock 127.0.0.12');
    $r = req('GET', '/', ['ip' => '127.0.0.12']);
    T::ok($r['code'] === 403 && (pow_config($r)['attempt'] ?? 0) === 1, 'po odblokowaniu: nowy test PoW (próba 1)');
    T::ok(strpos(cli('log 200'), "unblock") !== false, 'log: zdarzenie unblock');
    T::ok(strpos(cli('nonsense'), 'Użycie') !== false, 'nieznane polecenie => pomoc');

    // ------------------------------------------------------------------
    T::section('Błędy serwera');
    $log = (string) @file_get_contents($TMP . '/server.log');
    T::ok(!preg_match('/PHP (Warning|Notice|Fatal|Deprecated)/', $log), 'brak ostrzeżeń/błędów PHP w logu serwera', preg_match_all('/PHP (Warning|Notice|Fatal|Deprecated).*/', $log, $m) ? array_slice($m[0], 0, 5) : null);
} finally {
    stop_server($server);
    rm_rf($TMP);
}

T::finish();
