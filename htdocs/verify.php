<?php
declare(strict_types=1);

// Przyjmuje rozwiązanie PoW (POST: rand, counter) – odpowiednik submit-pow-solution.php z repozytorium.
require __DIR__ . '/../src/bootstrap.php';
powguard_handle_verify();
