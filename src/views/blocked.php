<?php
/**
 * Strona dla zablokowanego adresu IP.
 * @var array $d    wynik Guard (status blocked)
 * @var array $cfg  konfiguracja
 * @var string $base
 */
use PowGuard\Guard;
use function PowGuard\asset;
use function PowGuard\e;
use function PowGuard\fmt_left;
use function PowGuard\fmt_time;

$rate = $d['block_reason'] === Guard::REASON_RATE;
?>
<!doctype html>
<html lang="pl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= $rate ? '429 Zbyt wiele żądań' : '403 Dostęp zablokowany' ?></title>
    <link rel="icon" href="data:,">
    <link rel="stylesheet" href="<?= e(asset($base, 'assets/style.css')) ?>">
</head>
<body>
<main class="card card-blocked">
    <h1><?= $rate ? 'Zbyt wiele żądań' : 'Dostęp zablokowany' ?></h1>
    <p class="lead">
        Adres <code><?= e($d['ip']) ?></code>
        <?php if ($rate): ?>
            wysłał co najmniej <?= e($cfg['rate_window_limit']) ?> żądań w ciągu
            <?= e($cfg['rate_window_minutes']) ?> pełnych minut i został zablokowany
            na <?= e(fmt_left($cfg['rate_block_ttl'])) ?>.
        <?php else: ?>
            nie przeszedł testu Proof-of-Work w <?= e($cfg['max_attempts']) ?> próbach
            i został uznany za bota. Blokada trwa <?= e(fmt_left($cfg['block_ttl'])) ?>.
        <?php endif; ?>
    </p>
    <p>
        Blokada wygaśnie: <strong><?= e(fmt_time($d['blocked_until'])) ?></strong>
        (za <?= e(fmt_left($d['blocked_until'] - $d['now'])) ?>).
    </p>
    <?php if ($rate): ?>
        <p class="muted small">Odświeżanie tej strony nie skraca blokady.</p>
    <?php else: ?>
        <p class="muted small">Odświeżanie tej strony nie skraca blokady &mdash; częste odświeżanie
            (<?= e($cfg['rate_window_limit']) ?> żądań w <?= e($cfg['rate_window_minutes']) ?> min) wydłuży ją do
            <?= e(fmt_left($cfg['rate_block_ttl'])) ?>.</p>
    <?php endif; ?>
</main>
</body>
</html>
