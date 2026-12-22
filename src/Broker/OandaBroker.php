<?php
declare(strict_types=1);

namespace TA\Broker;

use TA\Config;
use TA\Data\OandaClient;
use TA\Db;
use TA\Market;

/**
 * Real orders through OANDA's v20 API. Use a PRACTICE account first.
 * A LIVE account is refused unless config 'allow_live_money' is true.
 * Assumes the OANDA account currency is USD.
 */
final class OandaBroker implements Broker
{
    public function __construct()
    {
        if (OandaClient::isLive() && Config::get('allow_live_money') !== true) {
            throw new \RuntimeException('Refusing to trade a LIVE OANDA account: set allow_live_money => true in config/config.php only after a proven demo record.');
        }
    }

    public function mode(): string
    {
        return 'oanda';
    }

    public function balance(): float
    {
        return (float) OandaClient::call('GET', OandaClient::accountPath('/summary'))['account']['balance'];
    }

    public function minUnits(string $symbol): float
    {
        return \TA\Market::unitStep($symbol);
    }

    public function price(string $symbol): float
    {
        $res = OandaClient::call('GET', OandaClient::accountPath('/pricing?instruments=' . OandaClient::instrument($symbol)));
        $p = $res['prices'][0] ?? throw new \RuntimeException("No OANDA price for $symbol");
        return ((float) $p['bids'][0]['price'] + (float) $p['asks'][0]['price']) / 2;
    }

    public function open(string $symbol, array $sig, float $units): array
    {
        $dir = $sig['side'] === 'buy' ? 1 : -1;
        $mid = $this->price($symbol);
        $dec = Market::decimals($symbol);
        $stop = round($mid - $dir * $sig['stop_dist'], $dec);
        $target = round($mid + $dir * $sig['target_dist'], $dec);
        $res = OandaClient::call('POST', OandaClient::accountPath('/orders'), ['order' => [
            'type' => 'MARKET',
            'instrument' => OandaClient::instrument($symbol),
            'units' => Market::isGold($symbol) ? number_format($dir * $units, 2, '.', '') : (string) (int) ($dir * $units),
            'timeInForce' => 'FOK',
            'positionFill' => 'DEFAULT',
            'stopLossOnFill' => ['price' => number_format($stop, $dec, '.', '')],
            'takeProfitOnFill' => ['price' => number_format($target, $dec, '.', '')],
        ]]);
        $fill = $res['orderFillTransaction'] ?? null;
        if (!$fill || empty($fill['tradeOpened']['tradeID'])) {
            $why = $res['orderCancelTransaction']['reason'] ?? 'unknown';
            throw new \RuntimeException("OANDA order not filled: $why");
        }
        return ['entry' => (float) $fill['price'], 'stop' => $stop, 'target' => $target, 'ref' => (string) $fill['tradeOpened']['tradeID']];
    }

    public function sync(): array
    {
        $closed = [];
        foreach (Db::all("SELECT * FROM trades WHERE mode='oanda' AND status='open'") as $t) {
            if ($t['expires_at'] !== null && time() >= (int) $t['expires_at']) {
                try {
                    $this->closeTrade($t); // time exit
                } catch (\Throwable $e) {
                    // already closed by SL/TP: fall through and read the final state
                }
            }
            $res = OandaClient::call('GET', OandaClient::accountPath('/trades/' . rawurlencode((string) $t['broker_ref'])));
            $ot = $res['trade'] ?? null;
            if (!$ot || $ot['state'] !== 'CLOSED') {
                continue;
            }
            $pnl = (float) $ot['realizedPL'];
            $exit = (float) ($ot['averageClosePrice'] ?? 0);
            $r = (float) $t['risk_amount'] > 0 ? $pnl / (float) $t['risk_amount'] : 0.0;
            $reason = !empty($ot['takeProfitOrder']['state']) && $ot['takeProfitOrder']['state'] === 'FILLED' ? 'target'
                : (!empty($ot['stopLossOrder']['state']) && $ot['stopLossOrder']['state'] === 'FILLED' ? 'stop'
                : ($t['expires_at'] !== null && time() >= (int) $t['expires_at'] ? 'time' : 'closed'));
            Db::exec(
                "UPDATE trades SET status='closed', exit_price=?, pnl=?, r_multiple=?, exit_reason=?, closed_at=? WHERE id=?",
                [$exit, round($pnl, 2), round($r, 3), $reason, (int) floor((float) ($ot['closeTime'] ?? time())), $t['id']]
            );
            $closed[] = array_merge($t, ['exit' => $exit, 'pnl' => $pnl, 'r' => $r, 'reason' => $reason]);
        }
        return $closed;
    }

    public function closeTrade(array $t): void
    {
        OandaClient::call('PUT', OandaClient::accountPath('/trades/' . rawurlencode((string) $t['broker_ref']) . '/close'));
    }
}
