<?php
// Local configuration. Do NOT commit this file (it holds secrets).
return [
    // Only ONE machine may run the agent for a broker account. false = this machine's cron exits at once.
    // Toggle with: php bin/runner.php on|off
    'agent_enabled' => true,

    'db' => [
        'host' => '127.0.0.1',
        'name' => 'trading_agent',
        'user' => 'trading_agent',
        'pass' => 'CHANGE_ME',
    ],
    // Dashboard login password hash. Change with:
    //   php -r 'echo password_hash("NEW_PASSWORD", PASSWORD_DEFAULT), PHP_EOL;'
    'web_password_hash' => '',

    // Market data: 'yahoo' (free, no key, good for research/paper) or 'oanda'.
    'data_provider' => 'yahoo',

    // OANDA v20 API. Create a free *practice* account at oanda.com, then
    // generate an API token. env: 'practice' or 'live'.
    'oanda' => [
        'env'        => 'practice',
        'token'      => '',
        'account_id' => '',
    ],

    // Hard risk ceiling: risk per trade (%) can never be set above this from the
    // dashboard. Raised from 2 to 10 on request to allow the dynamic 5-10% risk. Simulations (php bin/risksim.php) show that above ~2% the chance
    // of a 50% drawdown rises fast, and 30% per trade wipes out most accounts.
    'max_risk_per_trade_pct' => 10,

    // Hard safety switch. Even if the dashboard is set to OANDA mode, the agent
    // refuses to place orders on a LIVE (real money) account unless this is true.
    'allow_live_money' => false,

    // MetaTrader 5 bridge (Exness or any MT5 broker): the TradingAgentBridge EA
    // sends this key with every request. Put the same value in the EA's Token input.
    // Exness Trader API: create a key in the Exness Personal Area.
    'exness' => [
        'api_key'    => '',
        'secret_key' => '',
        'account_id' => '',
        'gateway'    => 'https://api.exness.com',
    ],

    'mt5_bridge_token' => 'change-me-to-a-long-random-string',

    // Claude Code CLI used for the weekly performance review (bin/review.php).
    'claude_bin' => '/usr/bin/claude',
];
