<?php
declare(strict_types=1);

// Ochrona PoW – musi być na samej górze, przed jakimkolwiek wyjściem.
require __DIR__ . '/../src/bootstrap.php';
$pow = powguard_protect();

use function PowGuard\asset;
use function PowGuard\e;
use function PowGuard\fmt_left;
use function PowGuard\fmt_time;

$cfg = powguard_config();
$base = $cfg['base_path'];
?>
<!doctype html>
<html lang="pl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Strona główna &ndash; demo PHP + Proof-of-Work</title>
    <link rel="icon" href="data:,">
    <link rel="stylesheet" href="<?= e(asset($base, 'assets/style.css')) ?>">
</head>
<body>
<main class="card card-wide">
    <p class="badge">&#10003; Test PoW zaliczony</p>
    <h1>Strona główna</h1>
    <p class="lead">
        Witaj! Widzisz tę stronę, ponieważ Twoja przeglądarka rozwiązała zadanie Proof-of-Work
        (mechanizm z <a href="https://github.com/shenzhu2/pow-php-wasm-demo" rel="noopener">pow-php-wasm-demo</a>),
        więc serwer uznał Cię za człowieka, a nie bota.
    </p>

    <h2>Twój status</h2>
    <table class="status-table">
        <tr><th>Adres IP</th><td><code><?= e($pow['ip']) ?></code><?php if ($pow['key'] !== $pow['ip']): ?> (zapisywany jako <code><?= e($pow['key']) ?></code>)<?php endif; ?></td></tr>
        <?php if ($pow['allowlisted']): ?>
            <tr><th>Akceptacja</th><td>adres na liście dozwolonych (<code>allowlist</code>) &mdash; bez testów i limitów</td></tr>
        <?php else: ?>
            <tr><th>Akceptacja ważna do</th><td><strong><?= e(fmt_time($pow['accepted_until'])) ?></strong> (jeszcze <?= e(fmt_left($pow['accepted_until'] - $pow['now'])) ?>)</td></tr>
            <tr><th>Żądania w tej minucie</th><td><?= e($pow['minute_hits']) ?> / <?= e($pow['minute_limit']) ?> <span class="muted">(powyżej &rarr; ponowny test PoW)</span></td></tr>
            <tr><th>Żądania w ostatnich <?= e($pow['window_minutes']) ?> pełnych minutach</th><td><?= e($pow['window_hits']) ?> / <?= e($pow['window_limit']) ?> <span class="muted">(osiągnięcie &rarr; blokada na <?= e(fmt_left($cfg['rate_block_ttl'])) ?>)</span></td></tr>
        <?php endif; ?>
    </table>

    <h2>Jak to działa</h2>
    <ul>
        <li>Każde wejście bez ważnej akceptacji to jeden test PoW. Przeglądarka liczy
            <code>sha256(sha256(hostname + timestamp + rand + counter))</code>, aż hash zacznie się od
            <?= e($cfg['difficulty']) ?> zer, i odsyła <code>counter</code> do serwera.</li>
        <li>Poprawne rozwiązanie &rarr; adres IP zaakceptowany na <?= e(fmt_left($cfg['accept_ttl'])) ?>.</li>
        <li><?= e($cfg['max_attempts']) ?> testów bez rozwiązania (np. bot bez JavaScriptu odświeżający stronę)
            &rarr; adres zablokowany na <?= e(fmt_left($cfg['block_ttl'])) ?> (HTTP 403).</li>
        <li>Więcej niż <?= e($cfg['rate_minute_limit']) ?> żądań w jednej pełnej minucie &rarr; akceptacja
            cofnięta, trzeba ponownie przejść test.</li>
        <li><?= e($cfg['rate_window_limit']) ?> lub więcej żądań w <?= e($cfg['rate_window_minutes']) ?> pełnych
            minutach &rarr; blokada na <?= e(fmt_left($cfg['rate_block_ttl'])) ?> (HTTP 429).</li>
    </ul>

    <div class="actions">
        <a class="button" href="<?= e($base) ?>/">Odśwież</a>
        <?php if (!$pow['allowlisted']): ?>
            <form method="post" action="<?= e($base) ?>/require-new-pow.php">
                <button type="submit" class="button button-secondary">Wymuś ponowny test PoW</button>
            </form>
        <?php endif; ?>
    </div>
</main>
</body>
</html>
