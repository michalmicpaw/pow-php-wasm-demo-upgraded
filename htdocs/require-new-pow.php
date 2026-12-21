<?php
declare(strict_types=1);

// Cofa akceptację bieżącego adresu IP (POST) – odpowiednik require-new-pow.php z repozytorium.
require __DIR__ . '/../src/bootstrap.php';
powguard_handle_revoke();
