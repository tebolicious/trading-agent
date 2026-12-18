<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use TA\Agent;
use TA\Broker\BrokerFactory;
use TA\Broker\OandaBroker;
use TA\Broker\PaperBroker;
use TA\CandleStore;
use TA\ClaudeReview;
use TA\Config;
use TA\Db;
use TA\Journal;
use TA\Optimizer;
use TA\Settings;

session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict', 'secure' => !empty($_SERVER['HTTPS']) || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https']);
session_start();

function h(mixed $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}
function money(mixed $v): string
{
    return ($v < 0 ? '-' : '') . '$' . number_format(abs((float) $v), 2);
}
function rfmt(mixed $v): string
{
    return $v === null ? '–' : sprintf('%+.2fR', (float) $v);
}
function when(mixed $ts): string
{
    return $ts ? gmdate('Y-m-d H:i', (int) $ts) : '–';
}
function csrf(): string
{
    $_SESSION['csrf'] ??= bin2hex(random_bytes(16));
    return '<input type="hidden" name="csrf" value="' . $_SESSION['csrf'] . '">';
}
function flash(?string $msg = null, string $kind = 'ok'): ?array
{
    if ($msg !== null) {
        $_SESSION['flash'] = [$msg, $kind];
        return null;
    }
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}
function redirect(string $page): never
{
    header('Location: ?page=' . urlencode($page));
    exit;
}
function webLock(string $name)
{
    $fh = fopen(TA_ROOT . "/storage/$name.lock", 'c');
    if (!$fh || !flock($fh, LOCK_EX | LOCK_NB)) {
        throw new RuntimeException("$name is already running (cron?) - try again in a minute");
    }
    return $fh;
}

// ---- Auth ------------------------------------------------------------------
$page = $_GET['page'] ?? 'dashboard';
if ($page === 'logout') {
    session_destroy();
    header('Location: ./');
    exit;
}
if (empty($_SESSION['auth'])) {
    $error = null;
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $hash = (string) Config::get('web_password_hash');
        if ($hash !== '' && password_verify((string) ($_POST['password'] ?? ''), $hash)) {
            session_regenerate_id(true);
            $_SESSION['auth'] = true;
            header('Location: ./');
            exit;
        }
        usleep(500000);
        $error = 'Wrong password';
    }
    require TA_ROOT . '/templates/login.php';
    exit;
}

// ---- Actions (POST) ----------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'] ?? '', (string) ($_POST['csrf'] ?? ''))) {
        http_response_code(400);
        exit('Bad CSRF token');
    }
    $action = $_POST['action'] ?? '';
    $back = $_POST['back'] ?? 'dashboard';
    set_time_limit(300);
    try {
        switch ($action) {
            case 'kill':
                Settings::set('trading_enabled', $_POST['value'] === '1' ? '1' : '0');
                Journal::log('system', 'Kill switch: trading ' . ($_POST['value'] === '1' ? 'ENABLED' : 'DISABLED') . ' from dashboard', [], null, null, 'warn');
                flash('Trading ' . ($_POST['value'] === '1' ? 'enabled' : 'disabled'));
                break;
            case 'settings':
                if (isset($_POST['risk_per_trade_pct'])) {
                    Settings::set('risk_per_trade_pct', trim((string) $_POST['risk_per_trade_pct'])); // validate first
                }
                foreach (Settings::DEFAULTS as $k => $_) {
                    if (isset($_POST[$k]) && $k !== 'trading_enabled') {
                        Settings::set($k, trim((string) $_POST[$k]));
                    }
                }
                Journal::log('system', 'Settings changed from dashboard', array_intersect_key($_POST, Settings::DEFAULTS));
                flash('Settings saved');
                break;
            case 'toggle_strategy':
                Db::exec('UPDATE strategies SET enabled = 1 - enabled WHERE id=?', [(int) $_POST['id']]);
                flash('Strategy updated');
                break;
            case 'run_agent':
                $l = webLock('agent');
                (new Agent())->run();
                flash('Agent cycle finished - see the journal');
                break;
            case 'run_optimizer':
                $l = webLock('optimize');
                foreach (Settings::list('watchlist') as $sym) {
                    foreach (Settings::timeframes() as $tf) {
                        CandleStore::sync($sym, $tf);
                    }
                }
                $res = Optimizer::runAll();
                $active = count(array_filter($res, fn ($r) => str_starts_with($r['result'], 'ACTIVE')));
                flash("Optimizer finished: $active market/strategy combinations show an edge");
                break;
            case 'review':
                $l = webLock('review');
                ClaudeReview::run();
                flash('Claude review written');
                break;
            case 'close_trade':
                $t = Db::one("SELECT * FROM trades WHERE id=? AND status='open'", [(int) $_POST['id']]);
                if ($t) {
                    if ($t['mode'] === 'paper') {
                        (new PaperBroker())->close($t, (float) CandleStore::lastClose($t['symbol']), 'manual');
                    } elseif ($t['mode'] === 'exness') {
                        $b = new TA\Broker\ExnessBroker();
                        $b->closeTrade($t);
                        sleep(2);
                        $b->sync();
                    } elseif ($t['mode'] === 'mt5') {
                        $b = new TA\Broker\Mt5Broker();
                        $b->closeTrade($t);
                        sleep(3);
                        $b = new TA\Broker\Mt5Broker(); // fresh state with the closing deal
                        $b->sync();
                    } else {
                        $b = new OandaBroker();
                        $b->closeTrade($t);
                        $b->sync();
                    }
                    Journal::log('manage', "Trade #{$t['id']} closed manually from dashboard", [], $t['strategy_id'] ? (int) $t['strategy_id'] : null, $t['symbol'], 'warn');
                    flash('Trade closed');
                }
                break;
            case 'reset_paper':
                Db::exec("DELETE FROM trades WHERE mode='paper'");
                Db::exec('REPLACE INTO paper_account (id, balance) VALUES (1, ?)', [Settings::float('starting_balance')]);
                Journal::log('system', 'Paper account reset to ' . Settings::get('starting_balance'), [], null, null, 'warn');
                flash('Paper account reset');
                break;
        }
    } catch (Throwable $e) {
        flash('Error: ' . $e->getMessage(), 'err');
    }
    redirect($back);
}

// ---- Pages -------------------------------------------------------------------
$pages = [
    'dashboard' => 'Dashboard',
    'strategies' => 'Strategies',
    'demotest' => 'Demo test',
    'trades' => 'Trades',
    'journal' => 'Journal',
    'reviews' => 'Reviews',
    'settings' => 'Settings',
    'playbook' => 'Playbook',
];
$hiddenPages = ['backtest' => 'Backtest trades'];   // reachable by link, not in the menu
if (!isset($pages[$page]) && !isset($hiddenPages[$page])) {
    $page = 'dashboard';
}
if ($page === 'backtest' && !empty($_GET['csv'])) {   // download the rebuilt trades as CSV
    $b = Db::one('SELECT * FROM backtests WHERE id = ?', [(int) ($_GET['id'] ?? 0)]);
    if (!$b) {
        http_response_code(404);
        exit('No such backtest result');
    }
    $g = TA\BacktestTrades::generate($b);
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9_-]/', '', "{$b['class']}_{$b['symbol']}_{$b['timeframe']}_{$b['sample']}") . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['n', 'entered_utc', 'side', 'entry', 'stop', 'target', 'exited_utc', 'exit', 'how', 'result_r']);
    foreach ($g['trades'] as $k => $t) {
        fputcsv($out, [$k + 1, gmdate('Y-m-d H:i', $t['entry_ts']), $t['side'], $t['entry'], $t['stop'], $t['target'], gmdate('Y-m-d H:i', $t['exit_ts']), $t['exit'], $t['reason'], round($t['r'], 3)]);
    }
    exit;
}
$mode = Settings::get('mode');
try {
    $broker = BrokerFactory::make();
    $balance = $broker->balance();
    $brokerError = null;
} catch (Throwable $e) {
    $balance = null;
    $brokerError = $e->getMessage();
}
ob_start();
require TA_ROOT . "/templates/$page.php";
$content = ob_get_clean();
require TA_ROOT . '/templates/layout.php';
