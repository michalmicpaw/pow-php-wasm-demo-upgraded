<?php
declare(strict_types=1);

namespace PowGuard;

/**
 * Logika ochrony: testy PoW, akceptacja/blokada adresów IP, limity żądań.
 *
 * Mechanizm PoW jest ten sam co w https://github.com/shenzhu2/pow-php-wasm-demo:
 *   hash = sha256_hex( sha256_hex( hostname . timestamp . rand . counter ) )
 *   rozwiązanie jest poprawne, gdy hash zaczyna się od `difficulty` zer.
 * Różnica: parametry zadania (hostname, timestamp, rand, difficulty) trzymamy
 * po stronie serwera w stanie adresu IP, a nie w sesji PHP – klient odsyła
 * tylko rand + counter, więc nie może niczego podmienić. Boty zwykle nie
 * trzymają ciasteczek, więc stan per IP (a nie per sesja) jest tu kluczowy.
 *
 * Reguły (wartości domyślne, patrz config.php):
 *  - adres zaakceptowany (poprawny PoW)              -> wpuszczany przez 1 h,
 *  - każde wyświetlenie strony bez akceptacji        -> nowy test PoW (próba n/10),
 *  - 11. żądanie bez rozwiązania (10 prób nieudanych) -> blokada na 1 h,
 *  - > 120 żądań w pełnej minucie                    -> akceptacja cofnięta, ponowny test,
 *  - >= 360 żądań w ostatnich 3 pełnych minutach     -> blokada na 24 h.
 * Żądania zablokowanych adresów też są liczone, więc bot dobijający się
 * w trakcie blokady 1 h dostaje blokadę 24 h.
 */
final class Guard
{
    public const STATUS_ALLOW = 'allow';
    public const STATUS_CHALLENGE = 'challenge';
    public const STATUS_BLOCKED = 'blocked';

    public const REASON_POW = 'pow';
    public const REASON_RATE = 'rate';

    /** @var callable(): int */
    private $clock;

    public function __construct(
        private array $cfg,
        private Store $store,
        private Logger $logger,
        ?callable $clock = null
    ) {
        $this->clock = $clock ?? static function (): int {
            return time();
        };
    }

    public function config(): array
    {
        return $this->cfg;
    }

    public function store(): Store
    {
        return $this->store;
    }

    public function logger(): Logger
    {
        return $this->logger;
    }

    public function now(): int
    {
        return ($this->clock)();
    }

    /**
     * Żądanie chronionej strony.
     * Zwraca wynik ze statusem allow | challenge (z danymi zadania) | blocked.
     */
    public function handlePage(string $key, string $ip, string $host): array
    {
        $now = $this->now();

        return $this->store->update($key, function (array &$s) use ($key, $ip, $host, $now): array {
            $blocked = $this->preamble($s, $key, $ip, $now);
            if ($blocked !== null) {
                return $blocked;
            }
            if ($s['accepted_until'] > $now) {
                return $this->result(self::STATUS_ALLOW, $s, $now);
            }

            return $this->challengeOrBlock($s, $host, $now);
        });
    }

    /**
     * Weryfikacja rozwiązania przesłanego przez przeglądarkę.
     * Wynik zawiera dodatkowo 'ok' (bool) i 'error' (null|kod błędu).
     */
    public function handleVerify(string $key, string $ip, string $rand, string $counter): array
    {
        $now = $this->now();

        return $this->store->update($key, function (array &$s) use ($key, $ip, $rand, $counter, $now): array {
            $blocked = $this->preamble($s, $key, $ip, $now);
            if ($blocked !== null) {
                return $blocked + ['ok' => false, 'error' => 'blocked'];
            }
            if ($s['accepted_until'] > $now) {
                // Np. druga karta rozwiązała zadanie chwilę wcześniej.
                return $this->result(self::STATUS_ALLOW, $s, $now) + ['ok' => true, 'error' => null];
            }

            // counter: liczba 32-bit bez zer wiodących (tak jak wypisuje ją solver C/WASM)
            if (!preg_match('/^[0-9A-Za-z]{20}$/D', $rand)
                || !preg_match('/^(0|[1-9][0-9]{0,9})$/D', $counter)
                || (int) $counter > 4294967295
            ) {
                return $this->result(self::STATUS_CHALLENGE, $s, $now) + ['ok' => false, 'error' => 'bad_request'];
            }

            $this->purgeChallenges($s, $now);
            $index = null;
            foreach ($s['challenges'] as $i => $c) {
                if (hash_equals((string) $c['rand'], $rand)) {
                    $index = $i;
                    break;
                }
            }
            if ($index === null) {
                return $this->result(self::STATUS_CHALLENGE, $s, $now) + ['ok' => false, 'error' => 'unknown_challenge'];
            }

            // Zadanie jest jednorazowe (ochrona przed powtórzeniem tego samego rozwiązania).
            $c = $s['challenges'][$index];
            array_splice($s['challenges'], $index, 1);

            if (self::isSolution((string) $c['host'], (string) $c['ts'], $rand, $counter, (int) $c['difficulty'])) {
                $s['accepted_until'] = $now + $this->cfg['accept_ttl'];
                $s['accepted_at'] = $now;
                $s['passed_total']++;
                $this->log($s, 'pass', sprintf(
                    'attempt=%d/%d difficulty=%d counter=%s solve_time=%ds until=%s',
                    $c['attempt'], $this->cfg['max_attempts'], $c['difficulty'], $counter,
                    $now - (int) $c['issued'], date('c', $s['accepted_until'])
                ));
                $this->resetCycle($s);

                return $this->result(self::STATUS_ALLOW, $s, $now) + ['ok' => true, 'error' => null];
            }

            $s['failed_total']++;
            $this->log($s, 'invalid', sprintf('attempt=%d/%d counter=%s', $c['attempt'], $this->cfg['max_attempts'], $counter));

            if ($s['attempts'] >= $this->cfg['max_attempts'] && $s['challenges'] === []) {
                $this->block($s, self::REASON_POW, $now, 'invalid solution for the last attempt');

                return $this->result(self::STATUS_BLOCKED, $s, $now) + ['ok' => false, 'error' => 'blocked'];
            }

            return $this->result(self::STATUS_CHALLENGE, $s, $now) + ['ok' => false, 'error' => 'invalid_solution'];
        });
    }

    /**
     * Cofnięcie akceptacji na życzenie użytkownika (odpowiednik require-new-pow.php
     * z repozytorium). Działa tylko dla zaakceptowanego adresu, więc bot nie może
     * w ten sposób wyzerować sobie licznika prób.
     */
    public function revoke(string $key, string $ip): array
    {
        $now = $this->now();

        return $this->store->update($key, function (array &$s) use ($key, $ip, $now): array {
            $blocked = $this->preamble($s, $key, $ip, $now);
            if ($blocked !== null) {
                return $blocked;
            }
            if ($s['accepted_until'] > $now) {
                $s['accepted_until'] = 0;
                $this->resetCycle($s);
                $this->log($s, 'revoke', 'user requested a new PoW test');
            }

            return $this->result(self::STATUS_CHALLENGE, $s, $now);
        });
    }

    /** Podgląd stanu bez liczenia żądania (CLI). */
    public function describe(string $key): ?array
    {
        $s = $this->store->read($key);
        if ($s === null) {
            return null;
        }
        $now = $this->now();
        $s = self::normalizeState($key, $s);
        $this->pruneMinutes($s, $now);

        return $this->result($this->statusOf($s, $now), $s, $now) + ['state' => $s];
    }

    public function gc(): array
    {
        $now = $this->now();

        return [
            'states' => $this->store->gc($now, $this->cfg['state_retention']),
            'logs' => $this->logger->gc($now, $this->cfg['log_retention_days']),
        ];
    }

    public static function isSolution(string $host, string $ts, string $rand, string $counter, int $difficulty): bool
    {
        $hash = hash('sha256', hash('sha256', $host . $ts . $rand . $counter));

        return strncmp($hash, str_repeat('0', $difficulty), $difficulty) === 0;
    }

    public static function freshState(string $key): array
    {
        return [
            'key' => $key,
            'last_ip' => '',
            'first_seen' => 0,
            'last_seen' => 0,
            'hits_total' => 0,
            'minutes' => [],          // pełna minuta (unix/60) => liczba żądań
            'accepted_until' => 0,
            'accepted_at' => 0,
            'blocked_until' => 0,
            'block_reason' => null,   // pow | rate
            'blocked_at' => 0,
            'blocks_total' => 0,
            'attempts' => 0,          // testy PoW wydane w bieżącym cyklu
            'last_attempt' => 0,
            'challenges' => [],       // aktywne (nierozwiązane) zadania
            'retest_minute' => -1,
            'passed_total' => 0,
            'failed_total' => 0,
        ];
    }

    /** Uzupełnia brakujące pola i naprawia złe typy (np. po ręcznej edycji pliku). */
    public static function normalizeState(string $key, array $s): array
    {
        $fresh = self::freshState($key);
        $s = array_replace($fresh, $s);
        foreach ($fresh as $k => $default) {
            if (is_array($default) && !is_array($s[$k])) {
                $s[$k] = $default;
            } elseif (is_int($default) && !is_int($s[$k])) {
                $s[$k] = is_numeric($s[$k]) ? (int) $s[$k] : $default;
            } elseif (is_string($default) && !is_string($s[$k])) {
                $s[$k] = $default;
            }
        }
        if (!in_array($s['block_reason'], [null, self::REASON_POW, self::REASON_RATE], true)) {
            $s['block_reason'] = self::REASON_POW;
        }
        $s['key'] = $key;

        return $s;
    }

    public function statusOf(array $s, int $now): string
    {
        if (($s['blocked_until'] ?? 0) > $now) {
            return self::STATUS_BLOCKED;
        }

        return ($s['accepted_until'] ?? 0) > $now ? self::STATUS_ALLOW : self::STATUS_CHALLENGE;
    }

    /**
     * Wspólne dla każdego żądania: zliczenie, limity, sprawdzenie blokady.
     * Zwraca wynik "blocked" albo null, gdy można iść dalej.
     */
    private function preamble(array &$s, string $key, string $ip, int $now): ?array
    {
        $s = self::normalizeState($key, $s);
        if ($s['first_seen'] === 0) {
            $s['first_seen'] = $now;
        }
        $s['last_seen'] = $now;
        $s['last_ip'] = $ip;
        $s['hits_total']++;

        // Liczniki w pełnych minutach (od :00 do :59), trzymamy tylko okno N minut.
        $minute = intdiv($now, 60);
        $window = $this->cfg['rate_window_minutes'];
        $this->pruneMinutes($s, $now);
        $s['minutes'][$minute] = ($s['minutes'][$minute] ?? 0) + 1;
        $minuteHits = $s['minutes'][$minute];
        $windowHits = array_sum($s['minutes']);

        if ($windowHits >= $this->cfg['rate_window_limit']
            && !($s['blocked_until'] > $now && $s['block_reason'] === self::REASON_RATE)
        ) {
            $this->block($s, self::REASON_RATE, $now, sprintf(
                '%d requests in %d full minutes (limit %d)', $windowHits, $window, $this->cfg['rate_window_limit']
            ));
        }

        if ($s['blocked_until'] > $now) {
            return $this->result(self::STATUS_BLOCKED, $s, $now);
        }

        if ($minuteHits > $this->cfg['rate_minute_limit'] && $s['retest_minute'] !== $minute) {
            $s['retest_minute'] = $minute;
            if ($s['accepted_until'] > $now) {
                $s['accepted_until'] = 0;
                $this->resetCycle($s);
                $this->log($s, 'retest', sprintf(
                    '%d requests in this minute (limit %d) - acceptance revoked', $minuteHits, $this->cfg['rate_minute_limit']
                ));
            }
        }

        return null;
    }

    private function challengeOrBlock(array &$s, string $host, int $now): array
    {
        // Stare, dawno porzucone próby nie liczą się do limitu.
        if ($s['attempts'] > 0 && $now - $s['last_attempt'] >= $this->cfg['attempt_window']) {
            $this->resetCycle($s);
        }
        $this->purgeChallenges($s, $now);

        if ($s['attempts'] >= $this->cfg['max_attempts']) {
            $this->block($s, self::REASON_POW, $now, sprintf('%d PoW tests issued, none solved', $s['attempts']));

            return $this->result(self::STATUS_BLOCKED, $s, $now);
        }

        $s['attempts']++;
        $s['last_attempt'] = $now;
        $challenge = [
            'rand' => self::randomString(20),
            // ISO-8601 UTC, dokładnie jak date("c") w solve-pow.php z repozytorium (25 znaków)
            'ts' => gmdate('Y-m-d\TH:i:s', $now) . '+00:00',
            'host' => $host,
            'difficulty' => $this->cfg['difficulty'],
            'issued' => $now,
            'attempt' => $s['attempts'],
        ];
        $s['challenges'][] = $challenge;
        if (count($s['challenges']) > $this->cfg['max_attempts']) {
            $s['challenges'] = array_slice($s['challenges'], -$this->cfg['max_attempts']);
        }
        $this->log($s, 'challenge', sprintf('attempt=%d/%d difficulty=%d', $s['attempts'], $this->cfg['max_attempts'], $this->cfg['difficulty']));

        return $this->result(self::STATUS_CHALLENGE, $s, $now) + ['challenge' => $challenge];
    }

    private function block(array &$s, string $reason, int $now, string $detail): void
    {
        $ttl = $reason === self::REASON_RATE ? $this->cfg['rate_block_ttl'] : $this->cfg['block_ttl'];
        $s['blocked_until'] = max((int) $s['blocked_until'], $now + $ttl);
        $s['block_reason'] = $reason;
        $s['blocked_at'] = $now;
        $s['blocks_total']++;
        $s['accepted_until'] = 0;
        $this->resetCycle($s);
        $this->log($s, $reason === self::REASON_RATE ? 'block_rate' : 'block_pow', sprintf(
            'until=%s %s', date('c', $s['blocked_until']), $detail
        ));
    }

    private function pruneMinutes(array &$s, int $now): void
    {
        $minute = intdiv($now, 60);
        $window = $this->cfg['rate_window_minutes'];
        foreach (array_keys($s['minutes']) as $m) {
            if ((int) $m <= $minute - $window || (int) $m > $minute) {
                unset($s['minutes'][$m]);
            }
        }
    }

    private function resetCycle(array &$s): void
    {
        $s['attempts'] = 0;
        $s['last_attempt'] = 0;
        $s['challenges'] = [];
    }

    private function purgeChallenges(array &$s, int $now): void
    {
        $ttl = $this->cfg['challenge_ttl'];
        $s['challenges'] = array_values(array_filter(
            $s['challenges'],
            static function ($c) use ($now, $ttl): bool {
                return is_array($c)
                    && isset($c['rand'], $c['issued'], $c['ts'], $c['host'], $c['difficulty'], $c['attempt'])
                    && (int) $c['issued'] + $ttl >= $now;
            }
        ));
    }

    private function result(string $status, array $s, int $now): array
    {
        $minute = intdiv($now, 60);

        return [
            'status' => $status,
            'key' => $s['key'],
            'ip' => $s['last_ip'],
            'now' => $now,
            'accepted_until' => (int) $s['accepted_until'],
            'blocked_until' => (int) $s['blocked_until'],
            'block_reason' => $s['blocked_until'] > $now ? $s['block_reason'] : null,
            'attempts' => (int) $s['attempts'],
            'max_attempts' => $this->cfg['max_attempts'],
            'minute_hits' => (int) ($s['minutes'][$minute] ?? 0),
            'minute_limit' => $this->cfg['rate_minute_limit'],
            'window_hits' => (int) array_sum($s['minutes']),
            'window_limit' => $this->cfg['rate_window_limit'],
            'window_minutes' => $this->cfg['rate_window_minutes'],
            'allowlisted' => false,
        ];
    }

    private function log(array $s, string $event, string $detail): void
    {
        $this->logger->log($this->now(), (string) $s['key'], (string) $s['last_ip'], $event, $detail);
    }

    /** Losowy ciąg [0-9a-zA-Z] z CSPRNG (jak random_str() w pow-functions.php z repozytorium). */
    public static function randomString(int $length): string
    {
        $keyspace = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $max = strlen($keyspace) - 1;
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $keyspace[random_int(0, $max)];
        }

        return $out;
    }
}
