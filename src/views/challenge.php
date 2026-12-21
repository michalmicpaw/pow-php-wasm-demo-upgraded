<?php
/**
 * Strona z testem PoW.
 * @var array $d          wynik Guard::handlePage()
 * @var array $cfg        konfiguracja
 * @var string $base      base_path
 * @var array $powConfig  parametry zadania dla pow-client.js
 */
use function PowGuard\asset;
use function PowGuard\e;
use function PowGuard\fmt_left;

$left = $d['max_attempts'] - $powConfig['attempt'];
?>
<!doctype html>
<html lang="pl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Sprawdzanie przeglądarki…</title>
    <link rel="icon" href="data:,">
    <link rel="stylesheet" href="<?= e(asset($base, 'assets/style.css')) ?>">
</head>
<body>
<main class="card">
    <h1>Sprawdzamy, czy nie jesteś botem…</h1>
    <p class="lead">
        Ta strona jest chroniona testem <strong>Proof-of-Work</strong>. Twoja przeglądarka rozwiązuje
        teraz małe zadanie obliczeniowe (podwójny SHA-256 liczony w WebAssembly).
        Zwykle trwa to chwilę &mdash; potem strona przeładuje się sama.
    </p>

    <div class="status" id="pow-status" role="status" aria-live="polite">
        <span class="spinner" id="pow-spinner" aria-hidden="true"></span>
        <span id="pow-status-text">Uruchamianie…</span>
    </div>
    <p class="muted" id="pow-meta">&nbsp;</p>

    <noscript>
        <div class="alert alert-error">
            <strong>Wymagany JavaScript i WebAssembly.</strong>
            Bez nich test nie może zostać wykonany, a każde odświeżenie strony liczy się jako nieudana próba.
        </div>
    </noscript>

    <div class="alert alert-info">
        Próba <strong><?= e($powConfig['attempt']) ?></strong> z <?= e($d['max_attempts']) ?>.
        <?php if ($left > 0): ?>
            Nie odświeżaj strony w trakcie liczenia &mdash; każde odświeżenie to nowa próba.
        <?php else: ?>
            <strong>To ostatnia próba</strong> &mdash; kolejne odświeżenie bez rozwiązania zablokuje adres.
        <?php endif; ?>
        Po <?= e($d['max_attempts']) ?> nieudanych próbach adres IP zostanie zablokowany
        na <?= e(fmt_left($cfg['block_ttl'])) ?>.
    </div>

    <details id="pow-details">
        <summary>Szczegóły zadania</summary>
        <dl class="kv">
            <dt>hostname</dt><dd><code><?= e($powConfig['hostname']) ?></code></dd>
            <dt>timestamp</dt><dd><code><?= e($powConfig['timestamp']) ?></code></dd>
            <dt>rand</dt><dd><code><?= e($powConfig['rand']) ?></code></dd>
            <dt>difficulty</dt><dd><code><?= e($powConfig['difficulty']) ?></code> (hash musi zaczynać się od tylu zer)</dd>
            <dt>counter</dt><dd><code id="pow-counter">&hellip;</code></dd>
            <dt>hash</dt><dd><code id="pow-hash" class="hash">&hellip;</code></dd>
        </dl>
    </details>

    <p class="muted small">Twój adres: <code><?= e($d['ip']) ?></code></p>
</main>

<script type="application/json" id="pow-config"><?= json_encode($powConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) ?></script>
<script src="<?= e(asset($base, 'pow/sha256.js')) ?>"></script>
<script src="<?= e(asset($base, 'pow/pow-client.js')) ?>"></script>
</body>
</html>
