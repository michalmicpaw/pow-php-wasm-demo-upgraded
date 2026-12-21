<?php
declare(strict_types=1);

namespace PowGuard;

/**
 * Dziennik zdarzeń: data/logs/events-RRRR-MM-DD.log
 * Format (TAB): czas  klucz  ip  zdarzenie  szczegóły
 * Format jest łatwy do podpięcia np. pod fail2ban (zdarzenia block_pow/block_rate).
 */
final class Logger
{
    public function __construct(private string $dir)
    {
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
    }

    public function log(int $time, string $key, string $ip, string $event, string $detail = ''): void
    {
        $line = implode("\t", [date('c', $time), $key, $ip, $event, $detail]) . "\n";
        @file_put_contents($this->file($time), $line, FILE_APPEND | LOCK_EX);
    }

    public function file(int $time): string
    {
        return $this->dir . '/events-' . date('Y-m-d', $time) . '.log';
    }

    /** @return string[] ostatnie $n linii z najnowszych plików logu */
    public function tail(int $n): array
    {
        $files = glob($this->dir . '/events-*.log') ?: [];
        rsort($files);
        $lines = [];
        foreach ($files as $file) {
            $chunk = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            $lines = array_merge($chunk, $lines);
            if (count($lines) >= $n) {
                break;
            }
        }

        return array_slice($lines, -$n);
    }

    public function gc(int $now, int $days): int
    {
        $removed = 0;
        $limit = date('Y-m-d', $now - $days * 86400);
        foreach (glob($this->dir . '/events-*.log') ?: [] as $file) {
            if (substr(basename($file, '.log'), 7) < $limit && @unlink($file)) {
                $removed++;
            }
        }

        return $removed;
    }
}
