<?php
declare(strict_types=1);

/*
 * Minimalny "framework" testowy (bez zależności): asercje, solver PoW w PHP,
 * katalogi tymczasowe.
 */

require_once __DIR__ . '/../src/bootstrap.php';

final class T
{
    public static int $pass = 0;
    public static int $fail = 0;
    public static array $failures = [];

    public static function section(string $name): void
    {
        echo "\n== {$name}\n";
    }

    public static function ok(bool $cond, string $msg, $debug = null): void
    {
        if ($cond) {
            self::$pass++;
            echo "  \033[32m✔\033[0m {$msg}\n";
        } else {
            self::$fail++;
            self::$failures[] = $msg;
            echo "  \033[31m✘ {$msg}\033[0m\n";
            if ($debug !== null) {
                echo '      ' . str_replace("\n", "\n      ", var_export($debug, true)) . "\n";
            }
        }
    }

    public static function eq($expected, $actual, string $msg): void
    {
        if ($expected === $actual) {
            self::ok(true, $msg);
        } else {
            self::ok(false, $msg . ' (oczekiwano ' . self::repr($expected) . ', jest ' . self::repr($actual) . ')');
        }
    }

    private static function repr($v): string
    {
        return is_array($v) ? (string) json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : var_export($v, true);
    }

    public static function finish(): void
    {
        echo "\n" . str_repeat('-', 60) . "\n";
        printf("Wynik: %d OK, %d BŁĘDÓW\n", self::$pass, self::$fail);
        foreach (self::$failures as $f) {
            echo "  - {$f}\n";
        }
        exit(self::$fail === 0 ? 0 : 1);
    }
}

/** Rozwiązuje zadanie tak samo jak solver WASM (szuka od $start w górę). */
function pow_solve(array $challenge, int $start = 0): string
{
    for ($c = $start; ; $c++) {
        if (PowGuard\Guard::isSolution($challenge['host'], $challenge['ts'], $challenge['rand'], (string) $c, (int) $challenge['difficulty'])) {
            return (string) $c;
        }
    }
}

/** Zwraca licznik, który NIE jest rozwiązaniem. */
function pow_wrong(array $challenge): string
{
    for ($c = 0; ; $c++) {
        if (!PowGuard\Guard::isSolution($challenge['host'], $challenge['ts'], $challenge['rand'], (string) $c, (int) $challenge['difficulty'])) {
            return (string) $c;
        }
    }
}

function tmp_dir(string $prefix): string
{
    $dir = sys_get_temp_dir() . '/' . $prefix . '-' . getmypid() . '-' . bin2hex(random_bytes(3));
    mkdir($dir, 0775, true);

    return $dir;
}

function rm_rf(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($dir);
}
