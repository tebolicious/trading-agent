<?php
declare(strict_types=1);

namespace TA;

/** Every decision the agent makes is written here (accountability). */
final class Journal
{
    public static bool $echo = false;

    public static function log(string $stage, string $message, array $data = [], ?int $strategyId = null, ?string $symbol = null, string $level = 'info'): void
    {
        $message = mb_substr($message, 0, 500);
        Db::insert('journal', [
            'level' => $level,
            'stage' => $stage,
            'strategy_id' => $strategyId,
            'symbol' => $symbol,
            'message' => $message,
            'data' => $data ? json_encode($data) : null,
        ]);
        if (self::$echo) {
            printf("[%s] %-8s %-5s %s%s\n", gmdate('Y-m-d H:i:s'), $stage, $level, $symbol ? "$symbol " : '', $message);
        }
    }
}
