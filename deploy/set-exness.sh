#!/usr/bin/env bash
# Run ON THE SERVER, in your own terminal, to give it the Exness API credentials:
#   ssh -t root@<server> 'bash /opt/trading-agent/deploy/set-exness.sh'
# The values are typed here (hidden) and written only to /opt/trading-agent/config/config.php.
# Do this LAST, after the laptop is switched off (php bin/runner.php off), so two machines never trade one account.
set -euo pipefail
CFG=${CFG:-/opt/trading-agent/config/config.php}
[ -f "$CFG" ] || { echo "$CFG not found - deploy first"; exit 1; }
# From the deploy pipeline the three values arrive as EXNESS_* environment variables (GitHub secrets);
# in your own terminal they are typed here instead.
ACC=${EXNESS_ACCOUNT_ID:-}; KEY=${EXNESS_API_KEY:-}; SEC=${EXNESS_SECRET_KEY:-}
[ -n "$ACC" ] || read -rp "Exness account id: " ACC
[ -n "$KEY" ] || { read -rsp "Exness API key: " KEY; echo; }
[ -n "$SEC" ] || { read -rsp "Exness secret key: " SEC; echo; }
export ACC KEY SEC CFG
php -r '
$f = getenv("CFG"); $s = file_get_contents($f);
$blk = "\x27exness\x27 => [\n        \x27api_key\x27    => " . var_export(getenv("KEY"), true) . ",\n        \x27secret_key\x27 => " . var_export(getenv("SEC"), true) . ",\n        \x27account_id\x27 => " . var_export(getenv("ACC"), true) . ",\n        \x27gateway\x27    => \x27https://api.exness.com\x27,\n    ]";
$n = 0;
$s = preg_replace("/\x27exness\x27\s*=>\s*\[.*?\n    \]/s", str_replace(["\\", "$"], ["\\\\", "\\$"], $blk), $s, 1, $n);
if (!$n) { fwrite(STDERR, "exness block not found in config\n"); exit(1); }
$s = preg_replace("/\x27data_provider\x27\s*=>\s*\x27[a-z]+\x27/", "\x27data_provider\x27 => \x27exness\x27", $s, 1);
file_put_contents($f, $s);
'
chown trader:trader "$CFG"; chmod 600 "$CFG"
sudo -u trader php -l "$CFG" >/dev/null && echo "Saved. Check with: sudo -u trader php /opt/trading-agent/bin/exness.php"
echo "Then switch the agent to Exness: sudo -u trader php /opt/trading-agent/bin/exness.php --use-exness"
