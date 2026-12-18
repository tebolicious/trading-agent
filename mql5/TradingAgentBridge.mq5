//+------------------------------------------------------------------+
//| TradingAgentBridge.mq5                                           |
//| Connects MetaTrader 5 (e.g. Exness) to the EDGE trading agent.   |
//|                                                                  |
//| Every few seconds it POSTs the account, quotes, its own open     |
//| positions and deals to <BridgeUrl> and executes the open/close   |
//| commands the agent sends back. It never decides trades itself.   |
//|                                                                  |
//| Setup: Tools > Options > Expert Advisors > tick "Allow WebRequest|
//| for listed URL" and add the address of BridgeUrl (e.g.           |
//| http://127.0.0.1:8000). Attach to any one chart, AutoTrading on. |
//+------------------------------------------------------------------+
#property copyright "EDGE trading agent"
#property version   "1.00"

#include <Trade\Trade.mqh>

input string BridgeUrl        = "http://127.0.0.1:8000/bridge.php"; // agent bridge URL
input string Token            = "";       // mt5_bridge_token from config/config.php
input int    PollSeconds      = 2;        // how often to report / fetch commands
input long   Magic            = 770077;   // marks this EA's trades
input int    SlippagePoints   = 30;       // max slippage for market orders
input bool   AllowRealAccount = false;    // second safety switch: refuse to OPEN on a real-money account

CTrade   trade;
string   g_bases[];        // agent symbols, e.g. EURUSD
string   g_names[];        // broker symbols, e.g. EURUSDm
string   g_results = "";   // JSON objects of executed commands, sent with the next report
long     g_done[];         // command ids already executed (never run twice)
ulong    g_lastDeal = 0;   // highest deal ticket already reported
datetime g_lastWarn = 0;

//+------------------------------------------------------------------+
int OnInit()
{
   if(StringLen(Token) < 20)
   {
      Alert("TradingAgentBridge: set the Token input (mt5_bridge_token in config/config.php)");
      return INIT_PARAMETERS_INCORRECT;
   }
   trade.SetExpertMagicNumber(Magic);
   trade.SetDeviationInPoints(SlippagePoints);
   ArrayResize(g_bases, 0);
   ArrayResize(g_names, 0);
   EventSetTimer((int)MathMax(1, PollSeconds));
   Print("TradingAgentBridge started. Account ", AccountInfoInteger(ACCOUNT_LOGIN), " on ", AccountInfoString(ACCOUNT_SERVER),
         IsReal() ? " (REAL MONEY)" : " (demo)");
   Sync();
   return INIT_SUCCEEDED;
}

void OnDeinit(const int reason) { EventKillTimer(); }
void OnTimer() { Sync(); }

bool IsReal() { return AccountInfoInteger(ACCOUNT_TRADE_MODE) == ACCOUNT_TRADE_MODE_REAL; }

//+------------------------------------------------------------------+
string Esc(string s)
{
   StringReplace(s, "\\", "\\\\");
   StringReplace(s, "\"", "\\\"");
   StringReplace(s, "\n", " ");
   StringReplace(s, "\r", " ");
   return s;
}

string Num(double v, int digits = 8) { return DoubleToString(v, digits); }

// Broker name for an agent symbol: EURUSD -> EURUSD, EURUSDm, EURUSD.raw ...
string Resolve(string base)
{
   for(int i = 0; i < ArraySize(g_bases); i++)
      if(g_bases[i] == base) return g_names[i];
   string found = "";
   bool custom;
   if(SymbolExist(base, custom)) found = base;
   else
   {
      int total = SymbolsTotal(false);
      for(int i = 0; i < total; i++)
      {
         string n = SymbolName(i, false);
         if(StringFind(n, base) == 0 && StringLen(n) <= StringLen(base) + 4)
         {
            if(found == "" || StringLen(n) < StringLen(found)) found = n;
         }
      }
   }
   if(found != "") SymbolSelect(found, true);
   int k = ArraySize(g_bases);
   ArrayResize(g_bases, k + 1);
   ArrayResize(g_names, k + 1);
   g_bases[k] = base;
   g_names[k] = found;
   if(found == "") Print("TradingAgentBridge: no broker symbol found for ", base);
   return found;
}

string BaseOf(string name)
{
   for(int i = 0; i < ArraySize(g_names); i++)
      if(g_names[i] == name) return g_bases[i];
   return name;
}

//+------------------------------------------------------------------+
string JsonAccount()
{
   return StringFormat("{\"login\":%I64d,\"server\":\"%s\",\"company\":\"%s\",\"currency\":\"%s\",\"trade_mode\":%d,\"leverage\":%I64d,\"balance\":%s,\"equity\":%s}",
      AccountInfoInteger(ACCOUNT_LOGIN), Esc(AccountInfoString(ACCOUNT_SERVER)), Esc(AccountInfoString(ACCOUNT_COMPANY)),
      AccountInfoString(ACCOUNT_CURRENCY), (int)AccountInfoInteger(ACCOUNT_TRADE_MODE), AccountInfoInteger(ACCOUNT_LEVERAGE),
      Num(AccountInfoDouble(ACCOUNT_BALANCE), 2), Num(AccountInfoDouble(ACCOUNT_EQUITY), 2));
}

string JsonQuotes()
{
   string s = "";
   for(int i = 0; i < ArraySize(g_bases); i++)
   {
      string n = g_names[i];
      if(n == "") continue;
      double bid = SymbolInfoDouble(n, SYMBOL_BID), ask = SymbolInfoDouble(n, SYMBOL_ASK);
      if(bid <= 0 || ask <= 0) continue;
      if(s != "") s += ",";
      s += StringFormat("{\"base\":\"%s\",\"name\":\"%s\",\"bid\":%s,\"ask\":%s,\"digits\":%d,\"point\":%s,\"contract\":%s,\"vmin\":%s,\"vstep\":%s,\"vmax\":%s,\"stops\":%d}",
         g_bases[i], Esc(n), Num(bid), Num(ask), (int)SymbolInfoInteger(n, SYMBOL_DIGITS), Num(SymbolInfoDouble(n, SYMBOL_POINT), 10),
         Num(SymbolInfoDouble(n, SYMBOL_TRADE_CONTRACT_SIZE), 2), Num(SymbolInfoDouble(n, SYMBOL_VOLUME_MIN), 2),
         Num(SymbolInfoDouble(n, SYMBOL_VOLUME_STEP), 2), Num(SymbolInfoDouble(n, SYMBOL_VOLUME_MAX), 2),
         (int)SymbolInfoInteger(n, SYMBOL_TRADE_STOPS_LEVEL));
   }
   return "[" + s + "]";
}

string JsonPositions()
{
   string s = "";
   for(int i = PositionsTotal() - 1; i >= 0; i--)
   {
      ulong t = PositionGetTicket(i);
      if(t == 0 || PositionGetInteger(POSITION_MAGIC) != Magic) continue;
      if(s != "") s += ",";
      s += StringFormat("{\"ticket\":%I64u,\"symbol\":\"%s\",\"base\":\"%s\",\"type\":%d,\"volume\":%s,\"open\":%s,\"sl\":%s,\"tp\":%s,\"profit\":%s,\"swap\":%s,\"time\":%I64d,\"comment\":\"%s\"}",
         t, Esc(PositionGetString(POSITION_SYMBOL)), BaseOf(PositionGetString(POSITION_SYMBOL)), (int)PositionGetInteger(POSITION_TYPE),
         Num(PositionGetDouble(POSITION_VOLUME), 2), Num(PositionGetDouble(POSITION_PRICE_OPEN)), Num(PositionGetDouble(POSITION_SL)),
         Num(PositionGetDouble(POSITION_TP)), Num(PositionGetDouble(POSITION_PROFIT), 2), Num(PositionGetDouble(POSITION_SWAP), 2),
         (long)PositionGetInteger(POSITION_TIME), Esc(PositionGetString(POSITION_COMMENT)));
   }
   return "[" + s + "]";
}

// Deals of positions this EA opened (stop-loss / take-profit closes included), last 3 days.
string JsonDeals(ulong &maxTicket)
{
   maxTicket = g_lastDeal;
   if(!HistorySelect(TimeCurrent() - 3 * 86400, TimeCurrent() + 86400)) return "[]";
   int n = HistoryDealsTotal();
   ulong ours[];
   for(int i = 0; i < n; i++)
   {
      ulong d = HistoryDealGetTicket(i);
      if(HistoryDealGetInteger(d, DEAL_MAGIC) == Magic && HistoryDealGetInteger(d, DEAL_ENTRY) == DEAL_ENTRY_IN)
      {
         int k = ArraySize(ours);
         ArrayResize(ours, k + 1);
         ours[k] = (ulong)HistoryDealGetInteger(d, DEAL_POSITION_ID);
      }
   }
   string s = "";
   for(int i = 0; i < n; i++)
   {
      ulong d = HistoryDealGetTicket(i);
      if(d <= g_lastDeal) continue;
      ulong pos = (ulong)HistoryDealGetInteger(d, DEAL_POSITION_ID);
      bool mine = false;
      for(int j = 0; j < ArraySize(ours); j++) if(ours[j] == pos) { mine = true; break; }
      if(!mine) continue;
      if(d > maxTicket) maxTicket = d;
      if(s != "") s += ",";
      s += StringFormat("{\"ticket\":%I64u,\"position\":%I64u,\"symbol\":\"%s\",\"entry\":%d,\"reason\":%d,\"volume\":%s,\"price\":%s,\"profit\":%s,\"commission\":%s,\"swap\":%s,\"fee\":%s,\"time\":%I64d}",
         d, pos, Esc(HistoryDealGetString(d, DEAL_SYMBOL)), (int)HistoryDealGetInteger(d, DEAL_ENTRY), (int)HistoryDealGetInteger(d, DEAL_REASON),
         Num(HistoryDealGetDouble(d, DEAL_VOLUME), 2), Num(HistoryDealGetDouble(d, DEAL_PRICE)), Num(HistoryDealGetDouble(d, DEAL_PROFIT), 2),
         Num(HistoryDealGetDouble(d, DEAL_COMMISSION), 2), Num(HistoryDealGetDouble(d, DEAL_SWAP), 2), Num(HistoryDealGetDouble(d, DEAL_FEE), 2),
         (long)HistoryDealGetInteger(d, DEAL_TIME));
   }
   return "[" + s + "]";
}

//+------------------------------------------------------------------+
bool Post(string body, string &reply)
{
   char data[], res[];
   string hdrs;
   int len = StringToCharArray(body, data, 0, WHOLE_ARRAY, CP_UTF8);
   ArrayResize(data, (int)MathMax(0, len - 1)); // drop the trailing NUL
   string headers = "Content-Type: application/json\r\nX-Bridge-Token: " + Token + "\r\n";
   ResetLastError();
   int code = WebRequest("POST", BridgeUrl, headers, 10000, data, res, hdrs);
   if(code == -1)
   {
      int err = GetLastError();
      if(TimeCurrent() - g_lastWarn > 60)
      {
         g_lastWarn = TimeCurrent();
         if(err == 4014) Print("TradingAgentBridge: add the bridge address to Tools > Options > Expert Advisors > Allow WebRequest");
         else Print("TradingAgentBridge: cannot reach ", BridgeUrl, " (error ", err, ")");
      }
      return false;
   }
   reply = CharArrayToString(res, 0, WHOLE_ARRAY, CP_UTF8);
   if(code != 200)
   {
      if(TimeCurrent() - g_lastWarn > 60) { g_lastWarn = TimeCurrent(); Print("TradingAgentBridge: HTTP ", code, " ", reply); }
      return false;
   }
   return true;
}

void Sync()
{
   ulong maxDeal;
   string deals = JsonDeals(maxDeal);
   long offset = (long)(TimeCurrent() - TimeGMT());
   string body = "{\"account\":" + JsonAccount() + ",\"tz_offset\":" + IntegerToString(offset) + ",\"quotes\":" + JsonQuotes()
               + ",\"positions\":" + JsonPositions() + ",\"deals\":" + deals + ",\"results\":[" + g_results + "]}";
   string reply;
   if(!Post(body, reply)) return;
   g_results = "";
   g_lastDeal = maxDeal;

   string lines[];
   int n = StringSplit(reply, '\n', lines);
   bool acted = false;
   for(int i = 0; i < n; i++)
   {
      string f[];
      int k = StringSplit(lines[i], '|', f);
      if(k >= 2 && f[0] == "SYMBOLS")
      {
         string syms[];
         int m = StringSplit(f[1], ',', syms);
         for(int j = 0; j < m; j++) if(syms[j] != "") Resolve(syms[j]);
      }
      else if(k >= 9 && f[0] == "CMD")
      {
         Execute(StringToInteger(f[1]), f[2], f[3], f[4], StringToDouble(f[5]), StringToDouble(f[6]), StringToDouble(f[7]), (ulong)StringToInteger(f[8]));
         acted = true;
      }
   }
   if(acted) Sync(); // report the results straight away
}

//+------------------------------------------------------------------+
void Result(long id, bool ok, string msg, ulong ticket = 0, double price = 0, double volume = 0)
{
   if(g_results != "") g_results += ",";
   g_results += StringFormat("{\"id\":%I64d,\"ok\":%d,\"ticket\":%I64u,\"price\":%s,\"volume\":%s,\"retcode\":%d,\"msg\":\"%s\"}",
      id, ok ? 1 : 0, ticket, Num(price), Num(volume, 2), (int)trade.ResultRetcode(), Esc(msg));
   Print("TradingAgentBridge command ", id, ok ? " OK: " : " FAILED: ", msg);
}

void Execute(long id, string action, string base, string side, double volume, double sl, double tp, ulong ticket)
{
   for(int i = 0; i < ArraySize(g_done); i++) if(g_done[i] == id) return;
   int k = ArraySize(g_done);
   ArrayResize(g_done, k + 1);
   g_done[k] = id;

   if(action == "close")
   {
      if(!PositionSelectByTicket(ticket)) { Result(id, true, "position already closed", ticket); return; }
      if(PositionGetInteger(POSITION_MAGIC) != Magic) { Result(id, false, "not this EA's position", ticket); return; }
      bool ok = trade.PositionClose(ticket, SlippagePoints);
      Result(id, ok && (trade.ResultRetcode() == TRADE_RETCODE_DONE || trade.ResultRetcode() == TRADE_RETCODE_PLACED),
             trade.ResultRetcodeDescription(), ticket, trade.ResultPrice());
      return;
   }
   if(action != "open") { Result(id, false, "unknown action " + action); return; }
   if(IsReal() && !AllowRealAccount) { Result(id, false, "real-money account and AllowRealAccount=false"); return; }
   if(!TerminalInfoInteger(TERMINAL_TRADE_ALLOWED) || !MQLInfoInteger(MQL_TRADE_ALLOWED)) { Result(id, false, "AutoTrading is off"); return; }

   string name = Resolve(base);
   if(name == "") { Result(id, false, "symbol not found: " + base); return; }
   trade.SetTypeFillingBySymbol(name);
   int digits = (int)SymbolInfoInteger(name, SYMBOL_DIGITS);
   sl = NormalizeDouble(sl, digits);
   tp = NormalizeDouble(tp, digits);
   string comment = "TA" + IntegerToString(id);
   bool ok = side == "buy" ? trade.Buy(volume, name, 0.0, sl, tp, comment) : trade.Sell(volume, name, 0.0, sl, tp, comment);
   uint rc = trade.ResultRetcode();
   if(!ok || (rc != TRADE_RETCODE_DONE && rc != TRADE_RETCODE_PLACED && rc != TRADE_RETCODE_DONE_PARTIAL))
   {
      Result(id, false, trade.ResultRetcodeDescription());
      return;
   }
   // position id of the new position (= ticket used by PositionSelectByTicket)
   ulong deal = trade.ResultDeal();
   ulong pos = trade.ResultOrder();
   if(deal > 0 && HistoryDealSelect(deal)) pos = (ulong)HistoryDealGetInteger(deal, DEAL_POSITION_ID);
   double price = trade.ResultPrice();
   double vol = trade.ResultVolume();
   // some servers ignore SL/TP on market orders: set them explicitly
   if(PositionSelectByTicket(pos) && (PositionGetDouble(POSITION_SL) == 0 || PositionGetDouble(POSITION_TP) == 0))
   {
      if(!trade.PositionModify(pos, sl, tp))
      {
         trade.PositionClose(pos, SlippagePoints); // never leave a position without a stop
         Result(id, false, "could not set stop/target - position closed: " + trade.ResultRetcodeDescription(), pos, price, vol);
         return;
      }
   }
   Result(id, true, "filled", pos, price, vol);
}
