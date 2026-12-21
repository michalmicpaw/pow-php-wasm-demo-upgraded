<?php
declare(strict_types=1);

namespace PowGuard;

/**
 * Stan adresów IP: jeden plik JSON na adres (data/ips/<adres>.json).
 *
 * Każda aktualizacja odbywa się pod wyłączną blokadą flock() tego jednego
 * pliku, więc równoległe żądania z tego samego IP nie gubią zliczeń,
 * a żądania z różnych IP nie blokują się nawzajem.
 */
final class Store
{
    private string $ipDir;

    public function __construct(string $dataDir)
    {
        $this->ipDir = $dataDir . '/ips';
        self::ensureDir($dataDir);
        self::ensureDir($this->ipDir);

        // Druga linia obrony, gdyby ktoś ustawił DocumentRoot na cały projekt.
        $htaccess = $dataDir . '/.htaccess';
        if (!is_file($htaccess)) {
            @file_put_contents($htaccess, "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n");
        }
    }

    /**
     * Atomowy odczyt-modyfikacja-zapis stanu jednego klucza.
     * Callback dostaje stan przez referencję i zwraca wynik.
     *
     * @template T
     * @param callable(array &$state): T $fn
     * @return T
     */
    public function update(string $key, callable $fn)
    {
        $path = $this->path($key);
        $fh = @fopen($path, 'c+');
        if ($fh === false) {
            throw new \RuntimeException("Nie można otworzyć pliku stanu {$path} (sprawdź uprawnienia katalogu danych).");
        }

        try {
            if (!flock($fh, LOCK_EX)) {
                throw new \RuntimeException("Nie można zablokować pliku stanu {$path}.");
            }
            $raw = stream_get_contents($fh);
            $state = ($raw === false || $raw === '') ? [] : json_decode($raw, true);
            if (!is_array($state)) {
                // Uszkodzony plik (np. po awarii dysku) – zaczynamy od czystego stanu.
                error_log("[powguard] Uszkodzony plik stanu {$path} - zresetowano.");
                $state = [];
            }

            $result = $fn($state);

            $json = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($json === false) {
                throw new \RuntimeException('Nie można zakodować stanu do JSON: ' . json_last_error_msg());
            }
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, $json . "\n");
            fflush($fh);

            return $result;
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    public function read(string $key): ?array
    {
        $path = $this->path($key);

        return is_file($path) ? self::readFile($path) : null;
    }

    public function delete(string $key): bool
    {
        $path = $this->path($key);

        return is_file($path) && unlink($path);
    }

    /** @return array<string, array> klucz => stan */
    public function all(): array
    {
        $out = [];
        foreach (glob($this->ipDir . '/*.json') ?: [] as $path) {
            $state = self::readFile($path);
            if ($state !== null) {
                $out[(string) ($state['key'] ?? basename($path, '.json'))] = $state;
            }
        }
        ksort($out, SORT_NATURAL);

        return $out;
    }

    /** Usuwa pliki stanu niemodyfikowane od $retention sekund. */
    public function gc(int $now, int $retention): int
    {
        $removed = 0;
        foreach (glob($this->ipDir . '/*.json') ?: [] as $path) {
            $mtime = @filemtime($path);
            if ($mtime !== false && $mtime < $now - $retention && @unlink($path)) {
                $removed++;
            }
        }

        return $removed;
    }

    public function path(string $key): string
    {
        // Klucz pochodzi z inet_ntop() (+ ewentualnie "/64"), ale sprawdzamy go
        // i tak, żeby nigdy nie dało się wyjść poza katalog danych.
        if (!preg_match('#^[0-9a-f.:]{2,45}(/[0-9]{1,3})?$#D', $key)) {
            throw new \InvalidArgumentException("Nieprawidłowy klucz adresu: {$key}");
        }

        return $this->ipDir . '/' . strtr($key, [':' => '_', '/' => '-']) . '.json';
    }

    private static function readFile(string $path): ?array
    {
        $fh = @fopen($path, 'r');
        if ($fh === false) {
            return null;
        }
        flock($fh, LOCK_SH);
        $raw = stream_get_contents($fh);
        flock($fh, LOCK_UN);
        fclose($fh);
        $state = json_decode((string) $raw, true);

        return is_array($state) ? $state : null;
    }

    private static function ensureDir(string $dir): void
    {
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        if (!is_dir($dir) || !is_writable($dir)) {
            throw new \RuntimeException("Katalog danych {$dir} nie istnieje lub nie jest zapisywalny dla użytkownika PHP.");
        }
    }
}
