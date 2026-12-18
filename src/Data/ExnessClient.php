<?php
declare(strict_types=1);

namespace TA\Data;

use TA\Config;
use TA\Db;

/**
 * Exness Trader API client (REST). Every request is signed with Ed25519:
 * EXN-DATA = base64url(compact JSON payload), EXN-SIGN = base64url(sign(payload bytes)).
 * Docs: https://www.exness-api.com/
 */
final class ExnessClient
{
    private string $apiKey;
    private string $secret;      // 64-byte libsodium secret key (seed + public key)
    public string $accountId;
    private string $gateway;
    private ?string $accessPoint = null;
    private static float $lastCandleCall = 0.0;

    public function __construct(?array $cfg = null)
    {
        $cfg ??= (array) Config::get('exness', []);
        $this->apiKey = (string) ($cfg['api_key'] ?? '');
        $hex = (string) ($cfg['secret_key'] ?? '');
        if ($this->apiKey === '' || !preg_match('/^[0-9a-f]{64}([0-9a-f]{64})?$/i', $hex)) {
            throw new \RuntimeException('Exness api_key / secret_key missing or invalid in config/config.php');
        }
        $seed = substr(hex2bin($hex), 0, 32);
        $this->secret = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($seed));
        $this->accountId = (string) ($cfg['account_id'] ?? '');
        $this->gateway = rtrim((string) ($cfg['gateway'] ?? 'https://api.exness.com'), '/');
    }

    public static function configured(): bool
    {
        $c = (array) Config::get('exness', []);
        return !empty($c['api_key']) && !empty($c['secret_key']) && !empty($c['account_id']);
    }

    public static function b64url(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    /** Signed headers for one request (public for the test vector). */
    public function sign(string $method, string $pathWithQuery, string $body, string $idempotencyKey, int $tsMs): array
    {
        $payload = json_encode([
            'api_key' => $this->apiKey,
            'idempotency_key' => $idempotencyKey,
            'timestamp' => $tsMs,
            'sign_version' => 1,
            'method' => strtoupper($method),
            'path' => $pathWithQuery,
            'body_hash' => self::b64url(hash('sha256', $body, true)),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return [
            'EXN-API-KEY' => $this->apiKey,
            'EXN-IDEMPOTENCY-KEY' => $idempotencyKey,
            'EXN-TIMESTAMP' => (string) $tsMs,
            'EXN-SIGN-VERSION' => '1',
            'EXN-DATA' => self::b64url($payload),
            'EXN-SIGN' => self::b64url(sodium_crypto_sign_detached($payload, $this->secret)),
        ];
    }

    /** Raw signed request against a base URL. Returns [status, decoded body]. */
    public function raw(string $method, string $base, string $path, array $query = [], ?array $json = null, ?string $idem = null): array
    {
        // getCandleHistory is limited to 2 requests/second per account: space those calls out
        if (str_contains($path, '/candles')) {
            $wait = self::$lastCandleCall + 0.6 - microtime(true);
            if ($wait > 0) {
                usleep((int) ($wait * 1e6));
            }
            self::$lastCandleCall = microtime(true);
        }
        $qs = $query ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '';
        $body = $json === null ? '' : json_encode($json, JSON_UNESCAPED_SLASHES);
        $idem = $method === 'GET' ? '' : ($idem ?? 'ta-' . bin2hex(random_bytes(10)));
        $h = $this->sign($method, $path . $qs, $body, $idem, (int) floor(microtime(true) * 1000));
        $headers = ['Accept: application/json', 'User-Agent: edge-trading-agent/1.0'];
        foreach ($h as $k => $v) {
            // curl drops "Name: " with an empty value; "Name;" sends it empty (required on signed GETs)
            $headers[] = $v === '' ? "$k;" : "$k: $v";
        }
        if ($json !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        [$status, $res] = Http::request($method, $base . $path . $qs, $headers, $json === null ? null : $body, 20);
        $data = json_decode($res, true);
        return [$status, is_array($data) ? $data : ['raw' => substr($res, 0, 300)]];
    }

    /** Account-scoped request via the account's Access Point. Throws on API errors. */
    public function call(string $method, string $path, array $query = [], ?array $json = null, ?string $idem = null): array
    {
        $path = str_replace('{account_id}', rawurlencode($this->accountId), $path);
        // One idempotency key for every attempt, so a retried order can never be placed twice.
        $idem = $method === 'GET' ? '' : ($idem ?? 'ta-' . bin2hex(random_bytes(10)));
        // Short blips (network/DNS, 429, 502-504, a one-off signature rejection) are retried up to 3 times.
        for ($try = 0; ; $try++) {
            if ($try > 0) {
                sleep($try);
            }
            try {
                [$status, $data] = $this->raw($method, $this->accessPoint(), $path, $query, $json, $idem);
            } catch (\RuntimeException $e) {
                if ($try >= 2) {
                    throw $e;
                }
                continue;
            }
            $transient = $status === 429 || ($status >= 502 && $status <= 504)
                || ($status === 401 && (int) ($data['code'] ?? 0) === 1001);
            if (!$transient || $try >= 2) {
                break;
            }
        }
        if ($status >= 400 || $status === 0) {
            $msg = $data['error_message'] ?? ($data['raw'] ?? 'HTTP ' . $status);
            throw new \RuntimeException(sprintf('Exness %s %s: %s (code %s, HTTP %d)%s', $method, $path, $msg, $data['code'] ?? '-', $status,
                isset($data['description']) ? ' - ' . $data['description'] : ''));
        }
        return $data;
    }

    /** Discover (and cache for a day) the Access Point host of the account. */
    public function accessPoint(): string
    {
        if ($this->accessPoint !== null) {
            return $this->accessPoint;
        }
        if ($this->accountId === '') {
            throw new \RuntimeException('Set exness.account_id in config/config.php (the account number shown in Key Management)');
        }
        $cacheKey = 'exness_access_point_' . $this->accountId;
        $cached = (string) Db::value('SELECT value FROM settings WHERE name=?', [$cacheKey]);
        if (preg_match('/^(\d+)\|(https:\/\/\S+)$/', $cached, $m) && (int) $m[1] > time() - 86400) {
            return $this->accessPoint = $m[2];
        }
        [$status, $data] = $this->raw('GET', $this->gateway, '/v1/trading/access-point', ['account_id' => $this->accountId]);
        if ($status !== 200 || empty($data['access_point'])) {
            throw new \RuntimeException('Exness access-point discovery failed: ' . ($data['error_message'] ?? $data['raw'] ?? "HTTP $status")
                . (isset($data['description']) ? ' - ' . $data['description'] : ''));
        }
        $this->accessPoint = rtrim((string) $data['access_point'], '/');
        Db::exec('REPLACE INTO settings (name, value) VALUES (?, ?)', [$cacheKey, time() . '|' . $this->accessPoint]);
        return $this->accessPoint;
    }
}
