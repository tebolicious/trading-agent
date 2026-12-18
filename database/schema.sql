-- Trading Agent schema (MySQL 8)

CREATE TABLE IF NOT EXISTS candles (
  symbol     VARCHAR(12)  NOT NULL,
  timeframe  VARCHAR(4)   NOT NULL,
  ts         INT UNSIGNED NOT NULL,          -- bar open time, unix seconds UTC
  open       DECIMAL(14,6) NOT NULL,
  high       DECIMAL(14,6) NOT NULL,
  low        DECIMAL(14,6) NOT NULL,
  close      DECIMAL(14,6) NOT NULL,
  volume     BIGINT NOT NULL DEFAULT 0,
  PRIMARY KEY (symbol, timeframe, ts)
) ENGINE=InnoDB;

-- A strategy = class + market + timeframe + parameters. The optimizer creates
-- and updates these; only status='active' AND enabled=1 may trade.
CREATE TABLE IF NOT EXISTS strategies (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  class        VARCHAR(40) NOT NULL,
  symbol       VARCHAR(12) NOT NULL,
  timeframe    VARCHAR(4)  NOT NULL,
  params       JSON NOT NULL,
  status       ENUM('candidate','active','retired') NOT NULL DEFAULT 'candidate',
  enabled      TINYINT(1) NOT NULL DEFAULT 1,
  pinned       TINYINT(1) NOT NULL DEFAULT 0,  -- manual forward trial: optimizer leaves it alone
  oos_expectancy DECIMAL(8,3) NULL,
  oos_win_rate   DECIMAL(6,2) NULL,
  oos_trades     INT NULL,
  last_bar_ts  INT UNSIGNED NULL,           -- last closed bar evaluated live
  notes        VARCHAR(255) NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_strategy (class, symbol, timeframe)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS backtests (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  run_id       VARCHAR(20) NOT NULL,
  class        VARCHAR(40) NOT NULL,
  symbol       VARCHAR(12) NOT NULL,
  timeframe    VARCHAR(4)  NOT NULL,
  params       JSON NOT NULL,
  sample       ENUM('in','out','full') NOT NULL,
  period_from  INT UNSIGNED NOT NULL,
  period_to    INT UNSIGNED NOT NULL,
  trades       INT NOT NULL,
  win_rate     DECIMAL(6,2) NOT NULL,
  avg_win_r    DECIMAL(8,3) NOT NULL,
  avg_loss_r   DECIMAL(8,3) NOT NULL,
  expectancy_r DECIMAL(8,3) NOT NULL,
  profit_factor DECIMAL(8,3) NOT NULL,
  net_r        DECIMAL(10,3) NOT NULL,
  max_dd_r     DECIMAL(10,3) NOT NULL,
  return_pct   DECIMAL(10,2) NOT NULL,
  selected     TINYINT(1) NOT NULL DEFAULT 0,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_run (run_id),
  KEY idx_market (symbol, timeframe, class)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS trades (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  strategy_id  INT NULL,
  mode         ENUM('paper','oanda','mt5','exness') NOT NULL,
  symbol       VARCHAR(12) NOT NULL,
  timeframe    VARCHAR(4) NOT NULL,
  side         ENUM('buy','sell') NOT NULL,
  units        DECIMAL(16,2) NOT NULL,
  entry_price  DECIMAL(14,6) NOT NULL,
  stop_loss    DECIMAL(14,6) NOT NULL,
  take_profit  DECIMAL(14,6) NOT NULL,
  risk_amount  DECIMAL(12,2) NOT NULL,       -- account currency (USD)
  opened_at    INT UNSIGNED NOT NULL,
  expires_at   INT UNSIGNED NULL,           -- time exit (e.g. end of London session)
  closed_at    INT UNSIGNED NULL,
  exit_price   DECIMAL(14,6) NULL,
  pnl          DECIMAL(12,2) NULL,
  r_multiple   DECIMAL(8,3) NULL,
  status       ENUM('open','closed') NOT NULL DEFAULT 'open',
  exit_reason  VARCHAR(40) NULL,
  broker_ref   VARCHAR(40) NULL,
  thesis       TEXT NULL,                    -- the IPDE reasoning at entry
  KEY idx_status (status),
  KEY idx_strategy (strategy_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS journal (
  id          BIGINT AUTO_INCREMENT PRIMARY KEY,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  level       ENUM('debug','info','warn','error') NOT NULL DEFAULT 'info',
  stage       ENUM('identify','predict','decide','execute','manage','learn','system') NOT NULL,
  strategy_id INT NULL,
  symbol      VARCHAR(12) NULL,
  message     VARCHAR(500) NOT NULL,
  data        JSON NULL,
  KEY idx_created (created_at),
  KEY idx_stage (stage)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS settings (
  name  VARCHAR(50) PRIMARY KEY,
  value VARCHAR(255) NOT NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS paper_account (
  id         TINYINT PRIMARY KEY,
  balance    DECIMAL(14,2) NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS reviews (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  content    MEDIUMTEXT NOT NULL
) ENGINE=InnoDB;

-- Saved analysis results (e.g. walk-forward demo replays)
CREATE TABLE IF NOT EXISTS reports (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  kind       VARCHAR(30) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  content    JSON NOT NULL,
  KEY idx_kind (kind, id)
) ENGINE=InnoDB;

-- Long history imported from 1-minute files (HistData.com, MT5 export). Used only
-- for research (walkforward --source=hist); never mixed with the live feed.
CREATE TABLE IF NOT EXISTS hist_candles LIKE candles;

-- MetaTrader 5 bridge (Exness etc.): the EA polls public/bridge.php
CREATE TABLE IF NOT EXISTS bridge_state (
  id         TINYINT PRIMARY KEY,
  account    JSON NULL,
  quotes     JSON NULL,
  positions  JSON NULL,
  last_seen  INT UNSIGNED NOT NULL DEFAULT 0,
  tz_offset  INT NOT NULL DEFAULT 0          -- broker server time minus UTC, seconds
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS bridge_commands (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  trade_id    INT NULL,
  action      ENUM('open','close') NOT NULL,
  symbol      VARCHAR(12) NOT NULL,
  side        ENUM('buy','sell') NULL,
  volume      DECIMAL(12,2) NULL,
  sl          DECIMAL(18,6) NULL,
  tp          DECIMAL(18,6) NULL,
  ticket      BIGINT UNSIGNED NULL,
  status      ENUM('pending','sent','done','error','expired','cancelled') NOT NULL DEFAULT 'pending',
  result      JSON NULL,
  created_at  INT UNSIGNED NOT NULL,
  updated_at  INT UNSIGNED NOT NULL,
  KEY (status)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS bridge_deals (
  ticket      BIGINT UNSIGNED PRIMARY KEY,
  position_id BIGINT UNSIGNED NOT NULL,
  symbol      VARCHAR(20) NOT NULL,
  entry       TINYINT NOT NULL,               -- 0 in, 1 out, 2 in/out, 3 out by
  reason      TINYINT NOT NULL,               -- 4 = stop loss, 5 = take profit
  volume      DECIMAL(12,2) NOT NULL,
  price       DECIMAL(18,6) NOT NULL,
  profit      DECIMAL(14,2) NOT NULL,
  commission  DECIMAL(14,2) NOT NULL,
  swap        DECIMAL(14,2) NOT NULL,
  fee         DECIMAL(14,2) NOT NULL,
  ts          INT UNSIGNED NOT NULL,          -- UTC
  KEY (position_id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS bridge_spreads (
  symbol  VARCHAR(12) NOT NULL,
  ts      INT UNSIGNED NOT NULL,
  spread  DECIMAL(10,2) NOT NULL,             -- in pips (gold: 0.1 USD)
  PRIMARY KEY (symbol, ts)
) ENGINE=InnoDB;
