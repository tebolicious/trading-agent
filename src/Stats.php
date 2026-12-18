<?php
declare(strict_types=1);

namespace TA;

/**
 * Expectancy = (win rate x average win) - (loss rate x average loss), in R.
 * A strategy has an EDGE only if expectancy > 0 after costs, over enough trades.
 *
 * Win rate alone means nothing: a strategy that wins 40-45% of trades is
 * profitable when its average win is big enough. It is profitable exactly when
 * win rate > break-even win rate = 1 / (1 + average win / average loss).
 *   payoff 2.0 -> needs 33.3%    payoff 1.5 -> needs 40%    payoff 1.0 -> needs 50%
 */
final class Stats
{
    /** @param float[] $rs R-multiple of each trade in order */
    public static function fromR(array $rs, float $riskPct = 1.0): array
    {
        $n = count($rs);
        $wins = array_values(array_filter($rs, fn ($r) => $r > 0));
        $losses = array_values(array_filter($rs, fn ($r) => $r <= 0));
        $grossWin = array_sum($wins);
        $grossLoss = -array_sum($losses);

        $equity = 0.0;
        $peak = 0.0;
        $maxDd = 0.0;
        $balance = 1.0;
        $maxStreak = $streak = 0;
        foreach ($rs as $r) {
            $equity += $r;
            $peak = max($peak, $equity);
            $maxDd = max($maxDd, $peak - $equity);
            $balance *= 1 + $r * $riskPct / 100;
            $streak = $r <= 0 ? $streak + 1 : 0;
            $maxStreak = max($maxStreak, $streak);
        }

        // Payoff = average win / average loss. Break-even win rate = 1 / (1 + payoff):
        // e.g. wins 2x the losses -> only 33.3% wins needed; 40-45% wins is then profitable.
        $avgWin = $wins ? $grossWin / count($wins) : 0.0;
        $avgLoss = $losses ? $grossLoss / count($losses) : 0.0;
        $payoff = $avgLoss > 0 ? $avgWin / $avgLoss : ($avgWin > 0 ? 99.0 : 0.0);
        $breakevenWr = $payoff > 0 ? 100 / (1 + $payoff) : 100.0;
        $winRate = $n ? 100 * count($wins) / $n : 0.0;

        return [
            'payoff' => $payoff,
            'breakeven_wr' => $breakevenWr,
            'wr_margin' => $winRate - $breakevenWr,   // > 0 means profitable (before compounding)
            'trades' => $n,
            'wins' => count($wins),
            'losses' => count($losses),
            'win_rate' => $n ? 100 * count($wins) / $n : 0.0,
            'avg_win_r' => $wins ? $grossWin / count($wins) : 0.0,
            'avg_loss_r' => $losses ? -$grossLoss / count($losses) : 0.0,
            'expectancy_r' => $n ? array_sum($rs) / $n : 0.0,
            'profit_factor' => $grossLoss > 0 ? $grossWin / $grossLoss : ($grossWin > 0 ? 99.0 : 0.0),
            'net_r' => array_sum($rs),
            'max_dd_r' => $maxDd,
            'max_losing_streak' => $maxStreak,
            'return_pct' => ($balance - 1) * 100,
        ];
    }

    /** Ranking score: rewards expectancy and sample size (similar to SQN). */
    public static function score(array $st): float
    {
        return $st['trades'] > 0 ? $st['expectancy_r'] * sqrt(min($st['trades'], 100)) : -INF;
    }
}
