<?php
declare(strict_types=1);

/*
 * Zgodność solvera WASM (z repozytorium) z weryfikacją w PHP:
 * zadania wydaje Guard, rozwiązuje prawdziwy htdocs/pow/pow-worker.js
 * (+ pow_wasm.js + pow_wasm.wasm) uruchomiony w Node.js w symulowanym
 * środowisku Web Workera, a sprawdza Guard::handleVerify(). Testuje też
 * zakresy liczników używane przez równoległe workery (start = i * 100 000 000).
 *
 *   php tests/WasmCompatTest.php        (wymaga node w PATH)
 */

require_once __DIR__ . '/lib.php';

use PowGuard\Config;
use PowGuard\Guard;
use PowGuard\Logger;
use PowGuard\Store;

$node = trim((string) shell_exec('command -v node 2>/dev/null'));
if ($node === '') {
    echo "Brak node w PATH – pomijam test zgodności WASM.\n";
    exit(0);
}

$DIR = tmp_dir('powguard-wasm');

try {
    foreach ([
        // [trudność, start licznika, host]
        [3, 0, 'localhost'],
        [4, 0, '127.0.0.1:8080'],
        [4, 100000000, 'example.com'],
        [4, 300000000, 'www.example.org:8443'],
        [4, 700000000, '[::1]:8080'],
        [5, 0, 'pow.example.test'],
    ] as [$difficulty, $start, $host]) {
        T::section("trudność {$difficulty}, start {$start}, host {$host}");
        $cfg = Config::validate(array_replace(Config::defaults(), ['data_dir' => $DIR, 'difficulty' => $difficulty, 'gc_probability' => 0]));
        $g = new Guard($cfg, new Store($DIR), new Logger($DIR . '/logs'));
        $ip = '192.0.2.' . random_int(1, 254);
        $d = $g->handlePage($ip, $ip, $host);
        $c = $d['challenge'];

        $cmd = implode(' ', array_map('escapeshellarg', [$node, __DIR__ . '/node-worker-harness.js', $c['host'], $c['ts'], $c['rand'], (string) $c['difficulty'], (string) $start]));
        $out = json_decode((string) shell_exec($cmd), true);
        T::ok(is_array($out) && isset($out['counter']), 'pow-worker.js (WASM) zwrócił licznik', $out);
        $msgs = implode(',', $out['messages'] ?? []);
        T::ok((bool) preg_match('/^ready(,rate)*,found$/D', $msgs), "worker: ready -> [rate...] -> found ({$msgs})");
        if (!is_array($out) || !isset($out['counter'])) {
            continue;
        }
        $counter = (string) $out['counter'];
        T::ok((int) $counter >= $start, "licznik {$counter} >= start (worker przeszukuje własny zakres)");
        T::ok(strlen($counter) <= 9, 'licznik mieści się w 9 cyfrach (bufor char[10] w C)');
        T::eq(pow_solve($c, $start), $counter, 'WASM i PHP znajdują to samo pierwsze rozwiązanie od startu');
        $r = $g->handleVerify($ip, $ip, $c['rand'], $counter);
        T::ok($r['ok'] === true, sprintf('PHP akceptuje rozwiązanie z WASM (%d ms w WASM)', $out['ms']), $r);
        T::eq(Guard::STATUS_ALLOW, $g->handlePage($ip, $ip, $host)['status'], 'adres zaakceptowany');
    }
} finally {
    rm_rf($DIR);
}

T::finish();
