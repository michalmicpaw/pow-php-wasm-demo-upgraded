<?php
declare(strict_types=1);

/*
 * Testy logiki (Guard/Store/ClientIp/Config) z symulowanym zegarem –
 * pozwala sprawdzić blokady 1 h / 24 h i okna minutowe bez czekania.
 *
 *   php tests/GuardTest.php
 */

require_once __DIR__ . '/lib.php';

use PowGuard\ClientIp;
use PowGuard\Config;
use PowGuard\Guard;
use PowGuard\Http;
use PowGuard\Logger;
use PowGuard\Store;

$DIR = tmp_dir('powguard-unit');
$NOW = intdiv(time(), 60) * 60;          // początek pełnej minuty
$T0 = $NOW;
$clock = static function () use (&$NOW): int {
    return $NOW;
};

function mk(string $dir, callable $clock, array $over = []): Guard
{
    $cfg = Config::validate(array_replace(Config::defaults(), ['data_dir' => $dir, 'difficulty' => 3, 'gc_probability' => 0], $over));

    return new Guard($cfg, new Store($dir), new Logger($dir . '/logs'), $clock);
}

$g = mk($DIR, $clock);
$HOST = 'example.test:8080';

$page = static function (string $ip) use (&$g, $HOST): array {
    return $g->handlePage(ClientIp::key($ip, 64), $ip, $HOST);
};
$verify = static function (string $ip, string $rand, string $counter) use (&$g): array {
    return $g->handleVerify(ClientIp::key($ip, 64), $ip, $rand, $counter);
};
/** Przechodzi test PoW (1 wejście + weryfikacja). */
$pass = static function (string $ip) use ($page, $verify): array {
    $d = $page($ip);
    if ($d['status'] !== Guard::STATUS_CHALLENGE) {
        return $d;
    }

    return $verify($ip, $d['challenge']['rand'], pow_solve($d['challenge']));
};
/** n żądań w tej samej sekundzie, zwraca ostatni wynik i licznik statusów. */
$burst = static function (string $ip, int $n) use ($page): array {
    $stats = [];
    $d = null;
    for ($i = 0; $i < $n; $i++) {
        $d = $page($ip);
        $stats[$d['status']] = ($stats[$d['status']] ?? 0) + 1;
    }

    return [$d, $stats];
};
$logHas = static function (string $event, string $ip) use ($DIR): bool {
    foreach (glob($DIR . '/logs/*.log') as $f) {
        foreach (file($f) as $line) {
            $cols = explode("\t", rtrim($line));
            if (($cols[2] ?? '') === $ip && ($cols[3] ?? '') === $event) {
                return true;
            }
        }
    }

    return false;
};

try {
    // ------------------------------------------------------------------
    T::section('Nowy adres dostaje zadanie PoW zgodne z formatem z repozytorium');
    $d = $page('198.51.100.1');
    T::eq(Guard::STATUS_CHALLENGE, $d['status'], 'status = challenge');
    T::eq(1, $d['challenge']['attempt'], 'próba nr 1');
    T::ok((bool) preg_match('/^[0-9A-Za-z]{20}$/', $d['challenge']['rand']), 'rand: 20 znaków [0-9A-Za-z]');
    T::ok((bool) preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\+00:00$/', $d['challenge']['ts']) && strlen($d['challenge']['ts']) === 25, 'timestamp ISO-8601 UTC, 25 znaków (bufor C)');
    T::eq(gmdate('c', $NOW), $d['challenge']['ts'], 'timestamp = gmdate("c") jak date("c") w UTC w repozytorium');
    T::eq($HOST, $d['challenge']['host'], 'hostname w zadaniu');
    T::eq(3, $d['challenge']['difficulty'], 'trudność z konfiguracji');
    T::ok(is_file($DIR . '/ips/198.51.100.1.json'), 'stan zapisany w pliku data/ips/198.51.100.1.json');
    T::ok($logHas('challenge', '198.51.100.1'), 'zdarzenie "challenge" w logu');

    // ------------------------------------------------------------------
    T::section('Bot bez JS: 10 odświeżeń bez rozwiązania => blokada 1 h');
    $ip = '198.51.100.2';
    $attempts = [];
    for ($i = 1; $i <= 10; $i++) {
        $NOW++;
        $d = $page($ip);
        $attempts[] = $d['status'] === Guard::STATUS_CHALLENGE ? $d['challenge']['attempt'] : $d['status'];
    }
    T::eq(range(1, 10), $attempts, 'odświeżenia 1..10 dostają zadania z numerami prób 1..10');
    $NOW++;
    $d = $page($ip);
    T::eq(Guard::STATUS_BLOCKED, $d['status'], '11. odświeżenie (10 nieudanych testów) => blokada');
    T::eq(Guard::REASON_POW, $d['block_reason'], 'powód blokady: pow');
    T::eq($NOW + 3600, $d['blocked_until'], 'blokada dokładnie na 3600 s');
    T::ok($logHas('block_pow', $ip), 'zdarzenie "block_pow" w logu');
    $blockedUntil = $d['blocked_until'];
    $NOW = $blockedUntil - 1;
    T::eq(Guard::STATUS_BLOCKED, $page($ip)['status'], 'po 3599 s nadal zablokowany');
    $NOW = $blockedUntil;
    $d = $page($ip);
    T::eq(Guard::STATUS_CHALLENGE, $d['status'], 'po 3600 s blokada wygasa => nowy test');
    T::eq(1, $d['challenge']['attempt'] ?? null, 'licznik prób zaczyna się od nowa');

    // ------------------------------------------------------------------
    T::section('Człowiek: poprawne rozwiązanie => akceptacja na 1 h');
    $ip = '198.51.100.3';
    $NOW += 60;
    $d = $page($ip);
    $r = $verify($ip, $d['challenge']['rand'], pow_solve($d['challenge']));
    T::ok($r['ok'] === true && $r['error'] === null, 'verify: ok');
    T::eq($NOW + 3600, $r['accepted_until'], 'akceptacja dokładnie na 3600 s');
    T::ok($logHas('pass', $ip), 'zdarzenie "pass" w logu');
    T::eq(Guard::STATUS_ALLOW, $page($ip)['status'], 'kolejne wejście: treść strony');
    $acceptedUntil = $r['accepted_until'];
    $NOW = $acceptedUntil - 1;
    T::eq(Guard::STATUS_ALLOW, $page($ip)['status'], 'po 3599 s nadal zaakceptowany');
    $NOW = $acceptedUntil;
    $d = $page($ip);
    T::eq(Guard::STATUS_CHALLENGE, $d['status'], 'po 3600 s akceptacja wygasa => ponowny test');
    T::eq(1, $d['challenge']['attempt'] ?? null, 'nowy cykl zaczyna się od próby 1');

    // ------------------------------------------------------------------
    T::section('Zaliczenie dopiero w 10. próbie nie blokuje');
    $ip = '198.51.100.4';
    $NOW += 60;
    for ($i = 1; $i <= 9; $i++) {
        $page($ip);
    }
    $d = $page($ip);
    T::eq(10, $d['challenge']['attempt'] ?? null, '10. próba wydana');
    $r = $verify($ip, $d['challenge']['rand'], pow_solve($d['challenge']));
    T::ok($r['ok'], 'rozwiązanie 10. zadania przyjęte');
    T::eq(Guard::STATUS_ALLOW, $page($ip)['status'], 'adres zaakceptowany, nie zablokowany');

    // ------------------------------------------------------------------
    T::section('Starsze zadanie z tego samego cyklu (inna karta) też jest ważne');
    $ip = '198.51.100.5';
    $d1 = $page($ip);
    $d2 = $page($ip);
    $r = $verify($ip, $d1['challenge']['rand'], pow_solve($d1['challenge']));
    T::ok($r['ok'], 'rozwiązanie zadania nr 1 przyjęte mimo wydania nr 2');
    $r = $verify($ip, $d2['challenge']['rand'], pow_solve($d2['challenge']));
    T::ok($r['ok'], 'druga karta: "już zaakceptowany" => ok');

    // ------------------------------------------------------------------
    T::section('Błędne rozwiązanie, powtórka, złe dane');
    $ip = '198.51.100.6';
    $d = $page($ip);
    $c = $d['challenge'];
    $r = $verify($ip, $c['rand'], pow_wrong($c));
    T::eq('invalid_solution', $r['error'], 'błędny counter => invalid_solution');
    T::ok($logHas('invalid', $ip), 'zdarzenie "invalid" w logu');
    $r = $verify($ip, $c['rand'], pow_solve($c));
    T::eq('unknown_challenge', $r['error'], 'zadanie jednorazowe: po błędnej próbie nie da się go użyć ponownie');
    $d = $page($ip);
    $c = $d['challenge'];
    $good = pow_solve($c);
    T::eq('bad_request', $verify($ip, 'short', $good)['error'], 'rand o złym formacie => bad_request');
    T::eq('bad_request', $verify($ip, $c['rand'], '0' . $good)['error'], 'counter z zerem wiodącym => bad_request');
    T::eq('bad_request', $verify($ip, $c['rand'], '4294967296')['error'], 'counter > 2^32-1 => bad_request');
    T::eq('bad_request', $verify($ip, $c['rand'], '-1')['error'], 'ujemny counter => bad_request');
    T::eq('bad_request', $verify($ip, $c['rand'], '')['error'], 'pusty counter => bad_request');
    T::eq('unknown_challenge', $verify($ip, str_repeat('A', 20), $good)['error'], 'nieznany rand => unknown_challenge');
    T::ok($verify($ip, $c['rand'], $good)['ok'], 'złe żądania nie zużyły zadania – poprawne rozwiązanie przyjęte');
    $r = $verify($ip, $c['rand'], $good);
    T::ok($r['ok'], 'powtórka po akceptacji: idempotentne ok');

    // ------------------------------------------------------------------
    T::section('10 błędnych rozwiązań => blokada od razu po ostatnim');
    $ip = '198.51.100.7';
    $last = null;
    for ($i = 1; $i <= 10; $i++) {
        $d = $page($ip);
        $last = $verify($ip, $d['challenge']['rand'], pow_wrong($d['challenge']));
    }
    T::eq('blocked', $last['error'], '10. błędne rozwiązanie => blocked');
    T::eq(Guard::STATUS_BLOCKED, $page($ip)['status'], 'adres zablokowany');

    // ------------------------------------------------------------------
    T::section('Zadanie jednego IP nie działa dla innego IP');
    $d = $page('198.51.100.8');
    $r = $verify('198.51.100.9', $d['challenge']['rand'], pow_solve($d['challenge']));
    T::eq('unknown_challenge', $r['error'], 'rozwiązanie z innego adresu odrzucone');
    T::eq(Guard::STATUS_CHALLENGE, $page('198.51.100.8')['status'], 'właściciel zadania nadal niezaakceptowany');

    // ------------------------------------------------------------------
    T::section('Ważność zadania (challenge_ttl = 600 s)');
    $ip = '198.51.100.10';
    $d = $page($ip);
    $NOW += 600;
    T::ok($verify($ip, $d['challenge']['rand'], pow_solve($d['challenge']))['ok'], 'po 600 s jeszcze ważne');
    $ip = '198.51.100.11';
    $d = $page($ip);
    $NOW += 601;
    T::eq('unknown_challenge', $verify($ip, $d['challenge']['rand'], pow_solve($d['challenge']))['error'], 'po 601 s wygasłe');

    // ------------------------------------------------------------------
    T::section('Okno prób: po godzinie bez prób licznik się zeruje');
    $ip = '198.51.100.12';
    for ($i = 0; $i < 5; $i++) {
        $d = $page($ip);
    }
    T::eq(5, $d['challenge']['attempt'], '5 prób');
    $NOW += 3599;
    T::eq(6, $page($ip)['challenge']['attempt'] ?? null, 'po 59:59 liczy dalej (6)');
    $NOW += 3600;
    T::eq(1, $page($ip)['challenge']['attempt'] ?? null, 'po 1 h przerwy znowu próba 1');

    // ------------------------------------------------------------------
    T::section('> 120 żądań w pełnej minucie => ponowny test PoW');
    $ip = '198.51.100.13';
    $NOW = (intdiv($NOW, 60) + 10) * 60;     // pełna minuta, poprzednie minuty poza oknem
    $pass($ip);
    $NOW += 60;                              // nowa minuta, licznik minutowy = 0
    [$d, $stats] = $burst($ip, 120);
    T::eq([Guard::STATUS_ALLOW => 120], $stats, '120 żądań w minucie: wszystkie wpuszczone');
    $d = $page($ip);
    T::eq(Guard::STATUS_CHALLENGE, $d['status'], '121. żądanie => akceptacja cofnięta, test PoW');
    T::eq(1, $d['challenge']['attempt'] ?? null, 'ponowny test zaczyna nowy cykl prób (1/10)');
    T::ok($logHas('retest', $ip), 'zdarzenie "retest" w logu');
    $r = $verify($ip, $d['challenge']['rand'], pow_solve($d['challenge']));
    T::ok($r['ok'], 'ponowny test zaliczony');
    T::eq(Guard::STATUS_ALLOW, $page($ip)['status'], 'w tej samej minucie nie ma kolejnego wymuszenia testu');
    $NOW += 60;
    [$d, $stats] = $burst($ip, 121);
    T::eq(Guard::STATUS_CHALLENGE, $d['status'], 'następna minuta, znowu 121 żądań => znowu test');

    // ------------------------------------------------------------------
    T::section('Minuty liczone od pełnej minuty (granica :59 / :00)');
    $ip = '198.51.100.14';
    $NOW = (intdiv($NOW, 60) + 10) * 60;
    $pass($ip);
    $NOW = (intdiv($NOW, 60) + 10) * 60 + 59;      // hh:mm:59
    [, $s1] = $burst($ip, 120);
    $NOW++;                                         // hh:mm+1:00
    [, $s2] = $burst($ip, 120);
    T::eq([Guard::STATUS_ALLOW => 120], $s1, '120 żądań w sekundzie :59 – wpuszczone');
    T::eq([Guard::STATUS_ALLOW => 120], $s2, '120 żądań w sekundzie :00 następnej minuty – wpuszczone (240 w 2 s, ale w dwóch pełnych minutach)');

    // ------------------------------------------------------------------
    T::section('>= 360 żądań w 3 pełnych minutach => blokada 24 h');
    $ip = '198.51.100.15';
    $NOW = (intdiv($NOW, 60) + 10) * 60;
    $pass($ip);
    $NOW += 5 * 60;                       // pass poza oknem 3 minut
    [, $a] = $burst($ip, 120);
    $NOW += 60;
    [, $b] = $burst($ip, 120);
    $NOW += 60;
    [$d, $c] = $burst($ip, 119);
    T::eq([Guard::STATUS_ALLOW => 359], ['allow' => ($a['allow'] ?? 0) + ($b['allow'] ?? 0) + ($c['allow'] ?? 0)], '359 żądań w 3 minutach (po 120/min) – wpuszczone');
    T::eq(359, $d['window_hits'], 'licznik okna = 359');
    $d = $page($ip);
    T::eq(Guard::STATUS_BLOCKED, $d['status'], '360. żądanie => blokada');
    T::eq(Guard::REASON_RATE, $d['block_reason'], 'powód: rate (=> HTTP 429)');
    T::eq($NOW + 86400, $d['blocked_until'], 'blokada dokładnie na 86400 s');
    T::ok($logHas('block_rate', $ip), 'zdarzenie "block_rate" w logu');
    $until = $d['blocked_until'];
    $NOW += 3600;
    $burst($ip, 400);
    T::eq($until, $page($ip)['blocked_until'], 'dalsze dobijanie się nie przedłuża już trwającej blokady 24 h');
    $NOW = $until - 1;
    T::eq(Guard::STATUS_BLOCKED, $page($ip)['status'], 'po 23:59:59 nadal zablokowany');
    $NOW = $until;
    T::eq(Guard::STATUS_CHALLENGE, $page($ip)['status'], 'po 24 h blokada wygasa => test PoW');

    // ------------------------------------------------------------------
    T::section('Okno 3 minut przesuwa się o pełne minuty');
    $ip = '198.51.100.16';
    $NOW = (intdiv($NOW, 60) + 10) * 60;
    $pass($ip);
    $NOW += 5 * 60;
    $burst($ip, 119);
    $NOW += 60;
    $burst($ip, 119);
    $NOW += 60;
    [$d] = $burst($ip, 119);
    T::eq(357, $d['window_hits'], 'minuty m..m+2: 357');
    $NOW += 60;
    [$d] = $burst($ip, 119);
    T::eq(Guard::STATUS_ALLOW, $d['status'], 'minuta m+3: najstarsza minuta wypada z okna');
    T::eq(357, $d['window_hits'], 'minuty m+1..m+3: 357');
    [$d] = $burst($ip, 1);
    T::eq(Guard::STATUS_ALLOW, $d['status'], '358 – jeszcze OK');
    [$d] = $burst($ip, 2);
    T::eq(Guard::STATUS_BLOCKED, $d['status'], '360 w oknie => blokada 24 h');

    // ------------------------------------------------------------------
    T::section('Bot dobijający się w trakcie blokady 1 h dostaje blokadę 24 h');
    $ip = '198.51.100.17';
    $NOW = (intdiv($NOW, 60) + 10) * 60;
    [$d] = $burst($ip, 11);
    T::eq(Guard::REASON_POW, $d['block_reason'], 'po 11 żądaniach: blokada 1 h (pow)');
    T::eq($NOW + 3600, $d['blocked_until'], '…na 3600 s');
    [$d] = $burst($ip, 348);
    T::eq(Guard::REASON_POW, $d['block_reason'], '359 żądań – nadal blokada 1 h');
    $d = $page($ip);
    T::eq(Guard::REASON_RATE, $d['block_reason'], '360 żądań w 3 min => eskalacja do blokady 24 h');
    T::eq($NOW + 86400, $d['blocked_until'], '…na 86400 s');

    // ------------------------------------------------------------------
    T::section('Cofnięcie akceptacji (require-new-pow.php)');
    $ip = '198.51.100.18';
    $NOW = (intdiv($NOW, 60) + 10) * 60;
    $pass($ip);
    $g->revoke(ClientIp::key($ip, 64), $ip);
    $d = $page($ip);
    T::eq(1, $d['challenge']['attempt'] ?? null, 'po cofnięciu: test od próby 1');
    $page($ip);
    $g->revoke(ClientIp::key($ip, 64), $ip);
    T::eq(3, $page($ip)['challenge']['attempt'] ?? null, 'cofnięcie bez akceptacji NIE zeruje prób (bot nie oszuka licznika)');

    // ------------------------------------------------------------------
    T::section('IPv6: grupowanie po /64, IPv4-mapped');
    T::eq('2001:db8:1:2::/64', ClientIp::key('2001:db8:1:2::5', 64), 'klucz IPv6 = sieć /64');
    T::eq('2001:db8:1:2::/64', ClientIp::key('2001:db8:1:2:ffff:ffff:ffff:ffff', 64), 'inny adres w tej samej /64 => ten sam klucz');
    T::eq('2001:db8:1:3::/64', ClientIp::key('2001:db8:1:3::1', 64), 'inna /64 => inny klucz');
    T::eq('2001:db8::1', ClientIp::key('2001:db8::1', 128), 'prefiks 128 => pełny adres');
    T::eq('1.2.3.4', ClientIp::normalize('::ffff:1.2.3.4'), 'IPv4-mapped IPv6 => IPv4');
    T::eq('2001:db8::1', ClientIp::normalize('2001:0DB8:0:0:0:0:0:1'), 'normalizacja IPv6');
    T::eq(null, ClientIp::normalize('1.2.3'), 'nieprawidłowy adres => null');
    $NOW = (intdiv($NOW, 60) + 10) * 60;
    $burst('2001:db8:aa:bb::1', 11);
    $d = $g->handlePage(ClientIp::key('2001:db8:aa:bb::99', 64), '2001:db8:aa:bb::99', $HOST);
    T::eq(Guard::STATUS_BLOCKED, $d['status'], 'blokada obejmuje cały prefiks /64');
    T::ok(is_file($DIR . '/ips/2001_db8_aa_bb__-64.json'), 'plik stanu IPv6: 2001_db8_aa_bb__-64.json');

    // ------------------------------------------------------------------
    T::section('Ustalanie IP: X-Forwarded-For tylko od zaufanych proxy');
    T::eq('203.0.113.9', ClientIp::detect(['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '1.1.1.1'], []), 'bez zaufanych proxy XFF ignorowany (anty-spoofing)');
    T::eq('203.0.113.9', ClientIp::detect(['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '1.1.1.1'], ['10.0.0.0/8']), 'XFF od niezaufanego nadawcy ignorowany');
    T::eq('1.2.3.4', ClientIp::detect(['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '6.6.6.6, 1.2.3.4'], ['10.0.0.0/8']), 'zaufane proxy: najbliższy niezaufany hop z prawej');
    T::eq('1.2.3.4', ClientIp::detect(['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '6.6.6.6, 1.2.3.4, 10.0.0.7'], ['10.0.0.0/8']), 'łańcuch zaufanych proxy pomijany');
    T::eq('10.0.0.1', ClientIp::detect(['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => 'garbage'], ['10.0.0.0/8']), 'śmieci w XFF => adres proxy');
    T::eq('0.0.0.0', ClientIp::detect([], []), 'brak REMOTE_ADDR => 0.0.0.0');
    T::ok(ClientIp::inCidr('192.168.1.7', '192.168.1.0/24') && !ClientIp::inCidr('192.168.2.1', '192.168.1.0/24'), 'CIDR IPv4');
    T::ok(ClientIp::inCidr('2001:db8::1', '2001:db8::/32') && !ClientIp::inCidr('2001:db9::1', '2001:db8::/32'), 'CIDR IPv6');
    T::ok(ClientIp::inCidr('10.1.2.3', '10.1.2.3') && !ClientIp::inCidr('10.1.2.3', '2001:db8::/32'), 'pojedynczy adres / mieszane rodziny');

    // ------------------------------------------------------------------
    T::section('Współbieżność: równoległe żądania z jednego IP nie gubią zliczeń (flock)');
    if (function_exists('pcntl_fork')) {
        $ip = '198.51.100.19';
        $key = ClientIp::key($ip, 64);
        $NOW = (intdiv($NOW, 60) + 10) * 60;
        $procs = 8;
        $per = 50;
        $pids = [];
        for ($p = 0; $p < $procs; $p++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                $gg = mk($DIR, $clock);
                for ($i = 0; $i < $per; $i++) {
                    $gg->handlePage($key, $ip, $HOST);
                }
                exit(0);
            }
            $pids[] = $pid;
        }
        $okChildren = true;
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
            $okChildren = $okChildren && pcntl_wexitstatus($status) === 0;
        }
        $s = (new Store($DIR))->read($key);
        T::ok($okChildren, "{$procs} procesów zakończyło się poprawnie");
        T::eq($procs * $per, $s['hits_total'] ?? null, "hits_total = {$procs}×{$per}");
        T::eq($procs * $per, array_sum($s['minutes'] ?? []), 'licznik minutowy kompletny');
        T::eq(Guard::REASON_RATE, $s['block_reason'] ?? null, '400 żądań naraz => blokada 24 h');
    } else {
        echo "  (pominięto – brak pcntl)\n";
    }

    // ------------------------------------------------------------------
    T::section('Odporność: uszkodzony plik stanu, bezpieczne ścieżki');
    $ip = '198.51.100.20';
    file_put_contents($DIR . '/ips/198.51.100.20.json', '{"broken json');
    $d = @$page($ip);
    T::eq(Guard::STATUS_CHALLENGE, $d['status'], 'uszkodzony plik => czysty stan, działa dalej');
    T::eq(1, (new Store($DIR))->read('198.51.100.20')['hits_total'] ?? null, 'stan odbudowany');
    file_put_contents($DIR . '/ips/198.51.100.22.json', json_encode([
        'challenges' => 'x', 'minutes' => 5, 'attempts' => 'abc', 'accepted_until' => '99', 'block_reason' => 'hack',
        'retest_minute' => null,
    ]));
    $d = $page('198.51.100.22');
    T::eq(Guard::STATUS_CHALLENGE, $d['status'], 'plik ze złymi typami pól => typy naprawione, działa dalej');
    T::eq(1, $d['challenge']['attempt'] ?? null, '…i liczy próby od 1');
    $threw = false;
    try {
        (new Store($DIR))->path('../../etc/passwd');
    } catch (\InvalidArgumentException $e) {
        $threw = true;
    }
    T::ok($threw, 'klucz z "../" odrzucony (brak path traversal)');
    T::ok(is_file($DIR . '/.htaccess'), 'data/.htaccess (deny) utworzony automatycznie');

    // ------------------------------------------------------------------
    T::section('Sprzątanie (GC) plików stanu i logów');
    $NOW = time();
    $gcGuard = mk($DIR, $clock);
    $old = $DIR . '/ips/198.51.100.200.json';
    $fresh = $DIR . '/ips/198.51.100.201.json';
    file_put_contents($old, '{}');
    file_put_contents($fresh, '{}');
    touch($old, time() - $gcGuard->config()['state_retention'] - 10);
    file_put_contents($DIR . '/logs/events-2000-01-01.log', "x\n");
    $r = $gcGuard->gc();
    T::ok(!is_file($old) && is_file($fresh), 'usunięto tylko stary plik stanu');
    T::ok(!is_file($DIR . '/logs/events-2000-01-01.log') && $r['logs'] === 1, 'usunięto stary log');
    T::ok($gcGuard->config()['state_retention'] >= 86400 + 3600, 'retencja >= najdłuższa blokada + 1 h');

    // ------------------------------------------------------------------
    T::section('Konfiguracja');
    $cfgFile = $DIR . '/cfg-typo.php';
    file_put_contents($cfgFile, "<?php return ['difficulyt' => 5];");
    $threw = null;
    try {
        Config::load($cfgFile);
    } catch (\RuntimeException $e) {
        $threw = $e->getMessage();
    }
    T::ok($threw !== null && strpos($threw, 'difficulyt') !== false, 'literówka w kluczu => czytelny błąd');
    foreach ([['difficulty' => 7], ['difficulty' => '4'], ['allowlist' => ['1.2.3.4/33']], ['trusted_proxies' => 'x'], ['hostname' => 'Bad Host'], ['timezone' => 'Mars/Base']] as $bad) {
        $threw = false;
        try {
            Config::validate(array_replace(Config::defaults(), $bad));
        } catch (\RuntimeException $e) {
            $threw = true;
        }
        T::ok($threw, 'odrzucona zła wartość: ' . json_encode($bad));
    }
    $c = Config::load(__DIR__ . '/../config.php');
    T::eq(realpath(__DIR__ . '/../data'), realpath($c['data_dir']) ?: $c['data_dir'], 'domyślny data_dir leży poza htdocs');
    T::ok(strpos((string) realpath(__DIR__ . '/../htdocs'), (string) $c['data_dir']) === false || $c['data_dir'] === dirname(__DIR__) . '/data', 'data_dir nie jest w htdocs');
    T::eq(10, $c['max_attempts'], 'config.php: max_attempts = 10');
    T::eq(3600, $c['accept_ttl'], 'config.php: akceptacja 1 h');
    T::eq(3600, $c['block_ttl'], 'config.php: blokada 1 h');
    T::eq(120, $c['rate_minute_limit'], 'config.php: 120/min');
    T::eq(360, $c['rate_window_limit'], 'config.php: 360 / 3 min');
    T::eq(86400, $c['rate_block_ttl'], 'config.php: blokada 24 h');

    // ------------------------------------------------------------------
    T::section('Bezpieczeństwo HTML/JS: nagłówek Host i dane zadania');
    $_SERVER['HTTP_HOST'] = '</script><script>alert(1)</script>';
    $_SERVER['SERVER_NAME'] = 'Example.ORG';
    T::eq('example.org', powguard_host(), 'złośliwy Host odrzucony => SERVER_NAME');
    $_SERVER['HTTP_HOST'] = str_repeat('a', 129);
    unset($_SERVER['SERVER_NAME']);
    T::eq('localhost', powguard_host(), 'Host > 128 znaków (limit bufora C) => localhost');
    $_SERVER['HTTP_HOST'] = 'Example.COM:8443';
    T::eq('example.com:8443', powguard_host(), 'poprawny Host z portem');
    // render widoku z "niebezpiecznym" hostem wstrzykniętym z pominięciem filtra
    $d = $page('198.51.100.21');
    $d['challenge']['host'] = '</script><img src=x onerror=alert(1)>';
    ob_start();
    $cfgView = $g->config();
    Http::render('challenge', ['d' => $d, 'cfg' => $cfgView, 'base' => '', 'powConfig' => [
        'hostname' => $d['challenge']['host'], 'timestamp' => $d['challenge']['ts'], 'rand' => $d['challenge']['rand'],
        'difficulty' => 3, 'attempt' => 1, 'maxAttempts' => 10, 'workers' => 4, 'verifyUrl' => '/verify.php', 'workerUrl' => '/pow/pow-worker.js',
    ]]);
    $html = ob_get_clean();
    T::ok(strpos($html, '</script><img') === false && strpos($html, '<img src=x') === false, 'dane zadania są escapowane w HTML i JSON');
    T::ok((bool) preg_match('#<script type="application/json" id="pow-config">(.*?)</script>#s', $html, $m) && json_decode($m[1], true)['hostname'] === $d['challenge']['host'], 'JSON konfiguracji poprawnie dekodowalny');
} finally {
    rm_rf($DIR);
}

T::finish();
