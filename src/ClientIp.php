<?php
declare(strict_types=1);

namespace PowGuard;

/**
 * Ustalanie adresu IP klienta, normalizacja i dopasowanie CIDR.
 */
final class ClientIp
{
    /**
     * Adres klienta. X-Forwarded-For jest brany pod uwagę WYŁĄCZNIE gdy
     * połączenie przyszło z zaufanego proxy (inaczej każdy bot mógłby
     * podać dowolny adres i obejść blokady).
     */
    public static function detect(array $server, array $trustedProxies): string
    {
        $ip = self::normalize((string) ($server['REMOTE_ADDR'] ?? '')) ?? '0.0.0.0';

        $xff = (string) ($server['HTTP_X_FORWARDED_FOR'] ?? '');
        if ($trustedProxies !== [] && $xff !== '' && self::matchesAny($ip, $trustedProxies)) {
            // Idziemy od prawej (najbliższy hop) i pomijamy kolejne zaufane proxy.
            foreach (array_reverse(explode(',', $xff)) as $hop) {
                $hopIp = self::normalize(trim($hop));
                if ($hopIp === null) {
                    break;
                }
                $ip = $hopIp;
                if (!self::matchesAny($hopIp, $trustedProxies)) {
                    break;
                }
            }
        }

        return $ip;
    }

    /** Kanoniczna postać adresu (IPv4-mapped IPv6 -> IPv4) albo null. */
    public static function normalize(string $ip): ?string
    {
        if ($ip === '' || strlen($ip) > 45) {
            return null;
        }
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return null;
        }
        if (strlen($bin) === 16 && strncmp($bin, str_repeat("\0", 10) . "\xff\xff", 12) === 0) {
            $bin = substr($bin, 12);
        }
        $out = inet_ntop($bin);

        return $out === false ? null : $out;
    }

    /**
     * Klucz, pod którym zapisywany jest stan. IPv4 = sam adres,
     * IPv6 = sieć /64 (klient zwykle dostaje całą /64 i może zmieniać adres).
     */
    public static function key(string $ip, int $ipv6Prefix): string
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return '0.0.0.0';
        }
        if (strlen($bin) === 4 || $ipv6Prefix >= 128) {
            return (string) inet_ntop($bin);
        }

        return inet_ntop(self::mask($bin, $ipv6Prefix)) . '/' . $ipv6Prefix;
    }

    public static function isValidCidr(string $cidr): bool
    {
        $parts = explode('/', $cidr, 2);
        $bin = @inet_pton($parts[0]);
        if ($bin === false) {
            return false;
        }
        if (!isset($parts[1])) {
            return true;
        }

        return preg_match('/^[0-9]{1,3}$/D', $parts[1]) === 1 && (int) $parts[1] <= strlen($bin) * 8;
    }

    public static function inCidr(string $ip, string $cidr): bool
    {
        $ipBin = @inet_pton($ip);
        $parts = explode('/', $cidr, 2);
        $netBin = @inet_pton($parts[0]);
        if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) {
            return false;
        }
        $bits = isset($parts[1]) ? (int) $parts[1] : strlen($netBin) * 8;

        return self::mask($ipBin, $bits) === self::mask($netBin, $bits);
    }

    public static function matchesAny(string $ip, array $cidrs): bool
    {
        foreach ($cidrs as $cidr) {
            if (self::inCidr($ip, (string) $cidr)) {
                return true;
            }
        }

        return false;
    }

    private static function mask(string $bin, int $bits): string
    {
        $out = '';
        $len = strlen($bin);
        for ($i = 0; $i < $len; $i++) {
            $take = max(0, min(8, $bits - $i * 8));
            $out .= chr(ord($bin[$i]) & ((0xFF << (8 - $take)) & 0xFF));
        }

        return $out;
    }
}
