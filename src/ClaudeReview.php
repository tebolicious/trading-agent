<?php
declare(strict_types=1);

namespace TA;

/**
 * Weekly coach: sends a performance summary to Claude Code (headless `claude -p`)
 * and stores the written review. Claude ADVISES; it does not change parameters
 * or place trades. Rules + data stay in charge of execution.
 */
final class ClaudeReview
{
    public static function buildReport(int $days = 7): string
    {
        $since = time() - $days * 86400;
        $mode = Settings::get('mode');
        $trades = Db::all(
            "SELECT t.id, t.symbol, t.timeframe, t.side, t.r_multiple, t.pnl, t.exit_reason, t.thesis, s.class
             FROM trades t LEFT JOIN strategies s ON s.id = t.strategy_id
             WHERE t.mode=? AND t.status='closed' AND t.closed_at >= ? ORDER BY t.closed_at",
            [$mode, $since]
        );
        $all = Stats::fromR(array_map('floatval', array_column($trades, 'r_multiple')));
        $strategies = Db::all('SELECT class, symbol, timeframe, status, enabled, params, oos_expectancy, oos_win_rate, oos_trades, notes FROM strategies ORDER BY status, oos_expectancy DESC');
        $journal = Db::all(
            "SELECT created_at, stage, level, symbol, message FROM journal WHERE level <> 'debug' AND created_at >= FROM_UNIXTIME(?) ORDER BY id DESC LIMIT 120",
            [$since]
        );
        $settings = Settings::all();

        $out = "# Trading agent report - last $days days (mode: $mode)\n\n";
        $out .= "## Settings (game plan)\n" . json_encode($settings, JSON_PRETTY_PRINT) . "\n\n";
        $out .= "## Closed trades stats\n" . json_encode($all, JSON_PRETTY_PRINT) . "\n\n";
        $out .= "## Closed trades\n";
        foreach ($trades as $t) {
            $out .= sprintf("- #%d %s %s %s %s: %+.2fR (%s)\n  %s\n", $t['id'], $t['class'], $t['symbol'], $t['timeframe'], $t['side'], $t['r_multiple'], $t['exit_reason'], str_replace("\n", ' | ', (string) $t['thesis']));
        }
        $out .= "\n## Strategies\n";
        foreach ($strategies as $s) {
            $out .= sprintf("- %s %s %s [%s%s] OOS exp %s, win %s%%, %s trades. %s params=%s\n", $s['class'], $s['symbol'], $s['timeframe'], $s['status'], $s['enabled'] ? '' : ',disabled', $s['oos_expectancy'], $s['oos_win_rate'], $s['oos_trades'], $s['notes'], $s['params']);
        }
        $out .= "\n## Journal (newest first)\n";
        foreach ($journal as $j) {
            $out .= "- {$j['created_at']} [{$j['stage']}/{$j['level']}] {$j['symbol']} {$j['message']}\n";
        }
        return $out;
    }

    public static function run(int $days = 7): string
    {
        $report = self::buildReport($days);
        $prompt = <<<TXT
You are the performance coach for an automated, rule-based forex trading agent
that uses the IPDE process (Identify, Predict, Decide, Execute) and the EDGE
principles (Expectancy, Discipline, Game plan, Emotional control).

Below is its report. Write a concise review in Markdown:
1. Performance verdict (expectancy in R, win rate, drawdown; is there evidence of an edge yet, given the sample size?)
2. What worked / what didn't, per strategy and market
3. Rule violations or risk concerns (over-trading, correlation, losing streaks)
4. 3-5 concrete, testable improvement ideas (new filters, parameter ranges, sessions, new strategy ideas). Each must be something the backtester could verify.
5. Recommendation: stay on demo, or evidence strong enough to consider OANDA practice/live? Be conservative and honest; never promise profits.

REPORT:
$report
TXT;
        $bin = (string) Config::get('claude_bin', 'claude');
        $proc = proc_open([$bin, '-p', '--output-format', 'text'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            throw new \RuntimeException("Could not start $bin");
        }
        fwrite($pipes[0], $prompt);
        fclose($pipes[0]);
        $text = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        if ($code !== 0 || trim((string) $text) === '') {
            throw new \RuntimeException("claude exited $code: " . trim($err ?: (string) $text));
        }
        Db::insert('reviews', ['content' => $text]);
        Journal::log('learn', 'Weekly Claude review written (see Reviews page)');
        return $text;
    }
}
