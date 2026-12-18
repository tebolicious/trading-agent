<?php
declare(strict_types=1);

namespace TA\Data;

use TA\Config;

/** Minimal OANDA v20 REST client. Docs: https://developer.oanda.com/rest-live-v20/introduction/ */
final class OandaClient
{
    public static function configured(): bool
    {
        return Config::get('oanda.token') !== '' && Config::get('oanda.account_id') !== '';
    }

    public static function isLive(): bool
    {
        return Config::get('oanda.env') === 'live';
    }

    public static function instrument(string $symbol): string
    {
        return substr($symbol, 0, 3) . '_' . substr($symbol, 3, 3);
    }

    public static function accountPath(string $suffix = ''): string
    {
        return '/v3/accounts/' . rawurlencode((string) Config::get('oanda.account_id')) . $suffix;
    }

    public static function call(string $method, string $path, ?array $body = null): array
    {
        if (!self::configured()) {
            throw new \RuntimeException('OANDA is not configured (config/config.php: oanda.token / oanda.account_id)');
        }
        $host = self::isLive() ? 'https://api-fxtrade.oanda.com' : 'https://api-fxpractice.oanda.com';
        [$status, $res] = Http::request($method, $host . $path, [
            'Authorization: Bearer ' . Config::get('oanda.token'),
            'Content-Type: application/json',
            'Accept-Datetime-Format: UNIX',
        ], $body === null ? null : json_encode($body));
        $json = json_decode($res, true) ?? [];
        if ($status >= 400) {
            throw new \RuntimeException("OANDA $method $path HTTP $status: " . ($json['errorMessage'] ?? substr($res, 0, 300)));
        }
        return $json;
    }
}
