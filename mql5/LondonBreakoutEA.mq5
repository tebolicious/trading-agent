//+------------------------------------------------------------------+
//| LondonBreakoutEA.mq5                                             |
//| MQL5 port of src/Strategy/LondonBreakout.php for the MT5         |
//| Strategy Tester. Same rules as the PHP backtester:               |
//|  - Asian range = H1 bars from RangeStart to RangeEnd London time |
//|  - only the FIRST close outside the range each day counts        |
//|  - entry at the next bar's open, stop StopFrac of the range back |
//|    inside it, target RR x risk, time exit at ExitHour London     |
//|  - skip days whose range > RangeMax x avg of previous 20 ranges  |
//| Chart time must be UTC (custom symbol from ImportCustomSymbol).  |
//| Writes every trade with its R multiple to Common/Files.          |
//+------------------------------------------------------------------+
#property strict
#include <Trade/Trade.mqh>

input double RangeStart = 0;    // range_start (London hour)
input double RangeEnd   = 7;    // range_end
input double EntryEnd   = 10;   // entry_end
input double ExitHour   = 16;   // exit_hour
input double StopFrac   = 1.0;  // stop_frac
input double RangeMax   = 1.0;  // range_max
input double RR         = 3.0;  // rr
input double RiskPct    = 0.5;  // % of balance risked per trade (hard cap 2)
input string TradesFile = "lb_trades.csv";
input long   Magic      = 880088;

CTrade trade;
datetime lastBar = 0;
long   curDay = -1;
double hi = -DBL_MAX, lo = DBL_MAX;
bool   broken = false;
double widths[];
datetime exitAt = 0;
// per-trade bookkeeping (position id -> initial stop distance)
long   posIds[];
double posRisk[];
string posWhy[];

bool IsBST(datetime t)
{
   MqlDateTime d; TimeToStruct(t, d);
   datetime s = LastSunday(d.year, 3) + 3600, e = LastSunday(d.year, 10) + 3600;
   return t >= s && t < e;
}
datetime LastSunday(int y, int m)
{
   MqlDateTime d; d.year = y; d.mon = m + 1; d.day = 1; d.hour = 0; d.min = 0; d.sec = 0;
   if(m == 12) { d.year = y + 1; d.mon = 1; }
   datetime t = StructToTime(d) - 86400; // last day of month
   MqlDateTime x; TimeToStruct(t, x);
   return t - x.day_of_week * 86400;
}
// London day number and hour, like TA\Session::london (offset taken at noon UTC)
void London(datetime t, long &day, double &hour)
{
   long noon = ((long)t / 86400) * 86400 + 43200;
   long local = (long)t + (IsBST((datetime)noon) ? 3600 : 0);
   day = local / 86400;
   hour = (double)(local % 86400) / 3600.0;
}
datetime LondonTs(long day, double hour)
{
   long approx = day * 86400 + (long)(hour * 3600);
   long noon = (approx / 86400) * 86400 + 43200;
   return (datetime)(approx - (IsBST((datetime)noon) ? 3600 : 0));
}

int OnInit()
{
   if(RiskPct > 2.0) { Print("RiskPct above the 2% ceiling"); return INIT_PARAMETERS_INCORRECT; }
   if(PeriodSeconds() != 3600) { Print("attach to H1"); return INIT_PARAMETERS_INCORRECT; }
   trade.SetExpertMagicNumber(Magic);
   trade.SetDeviationInPoints(50);
   return INIT_SUCCEEDED;
}

bool HavePos()
{
   for(int i = PositionsTotal() - 1; i >= 0; i--)
      if(PositionGetSymbol(i) == _Symbol && PositionGetInteger(POSITION_MAGIC) == Magic) return true;
   return false;
}

void OnTick()
{
   datetime t0 = iTime(_Symbol, PERIOD_H1, 0);
   if(t0 == lastBar) return;
   lastBar = t0;
   MqlRates r[]; ArraySetAsSeries(r, true);
   if(CopyRates(_Symbol, PERIOD_H1, 1, 1, r) != 1) return;
   datetime t = r[0].time; // closed bar
   double c = r[0].close;

   // 1) time exit at the close of the bar that reaches exit time
   if(HavePos() && exitAt > 0 && t + 3600 >= exitAt)
   {
      for(int i = PositionsTotal() - 1; i >= 0; i--)
         if(PositionGetSymbol(i) == _Symbol && PositionGetInteger(POSITION_MAGIC) == Magic)
            trade.PositionClose(PositionGetInteger(POSITION_TICKET));
   }

   // 2) Asian range state (TA\Session::asianRange)
   long d; double h; London(t, d, h);
   if(d != curDay)
   {
      if(curDay >= 0 && hi > -DBL_MAX)
      {
         int n = ArraySize(widths); ArrayResize(widths, n + 1); widths[n] = hi - lo;
         if(ArraySize(widths) > 20) ArrayRemove(widths, 0, 1);
      }
      curDay = d; hi = -DBL_MAX; lo = DBL_MAX; broken = false;
   }
   if(h >= RangeStart && h < RangeEnd)
   {
      hi = MathMax(hi, r[0].high); lo = MathMin(lo, r[0].low);
      return;
   }
   if(!(h >= RangeEnd && hi > -DBL_MAX)) return;
   bool first = false;
   if(!broken && (c > hi || c < lo)) { first = true; broken = true; }

   // 3) signal (LondonBreakout::signal)
   if(!first || h >= EntryEnd || HavePos()) return;
   double w = hi - lo;
   if(w <= 0 || ArraySize(widths) < 10) return;
   double avgw = 0; for(int i = 0; i < ArraySize(widths); i++) avgw += widths[i]; avgw /= ArraySize(widths);
   if(w > avgw * RangeMax) return;

   bool buy = c > hi;
   double stopDist = buy ? c - (hi - StopFrac * w) : (lo + StopFrac * w) - c;
   if(stopDist <= 0) return;
   double mid = SymbolInfoDouble(_Symbol, SYMBOL_BID); // open of the new bar (bars are bid)
   double ask = SymbolInfoDouble(_Symbol, SYMBOL_ASK);
   double sl = buy ? mid - stopDist : mid + stopDist;
   double tp = buy ? mid + stopDist * RR : mid - stopDist * RR;
   double entry = buy ? ask : mid;
   double riskPx = MathAbs(entry - sl) + (buy ? 0 : ask - mid);
   double tickVal = SymbolInfoDouble(_Symbol, SYMBOL_TRADE_TICK_VALUE);
   double tickSz = SymbolInfoDouble(_Symbol, SYMBOL_TRADE_TICK_SIZE);
   double step = SymbolInfoDouble(_Symbol, SYMBOL_VOLUME_STEP);
   double lots = AccountInfoDouble(ACCOUNT_BALANCE) * RiskPct / 100.0 / (riskPx / tickSz * tickVal);
   lots = MathFloor(lots / step) * step;
   lots = MathMin(lots, SymbolInfoDouble(_Symbol, SYMBOL_VOLUME_MAX));
   if(lots < SymbolInfoDouble(_Symbol, SYMBOL_VOLUME_MIN)) return;
   int dg = (int)SymbolInfoInteger(_Symbol, SYMBOL_DIGITS);
   string why = StringFormat("%s range %s-%s (%.0f%% of avg)", buy ? "above" : "below",
                             DoubleToString(lo, dg), DoubleToString(hi, dg), 100 * w / avgw);
   bool ok = buy ? trade.Buy(lots, _Symbol, 0, NormalizeDouble(sl, dg), NormalizeDouble(tp, dg), why)
                 : trade.Sell(lots, _Symbol, 0, NormalizeDouble(sl, dg), NormalizeDouble(tp, dg), why);
   if(ok)
   {
      exitAt = LondonTs(d, ExitHour);
      ulong deal = trade.ResultDeal();
      if(HistoryDealSelect(deal))
      {
         long pid = HistoryDealGetInteger(deal, DEAL_POSITION_ID);
         double px = HistoryDealGetDouble(deal, DEAL_PRICE);
         int n = ArraySize(posIds);
         ArrayResize(posIds, n + 1); ArrayResize(posRisk, n + 1); ArrayResize(posWhy, n + 1);
         posIds[n] = pid; posRisk[n] = MathAbs(px - sl); posWhy[n] = why;
      }
   }
}

double RList[];
void Collect()
{
   ArrayResize(RList, 0);
   HistorySelect(0, D'2100.01.01');
   int fh = FileOpen(TradesFile, FILE_WRITE | FILE_CSV | FILE_ANSI | FILE_COMMON, ',');
   if(fh != INVALID_HANDLE) FileWrite(fh, "entry_time", "exit_time", "side", "entry", "exit", "stop_dist", "r", "reason", "profit", "why");
   for(int i = 0; i < HistoryDealsTotal(); i++)
   {
      ulong dl = HistoryDealGetTicket(i);
      if(HistoryDealGetInteger(dl, DEAL_ENTRY) != DEAL_ENTRY_OUT) continue;
      long pid = HistoryDealGetInteger(dl, DEAL_POSITION_ID);
      int k = -1; for(int j = 0; j < ArraySize(posIds); j++) if(posIds[j] == pid) { k = j; break; }
      if(k < 0 || posRisk[k] <= 0) continue;
      // the opening deal
      double inPx = 0; datetime inT = 0; long type = 0;
      for(int j = 0; j < HistoryDealsTotal(); j++)
      {
         ulong di = HistoryDealGetTicket(j);
         if(HistoryDealGetInteger(di, DEAL_POSITION_ID) == pid && HistoryDealGetInteger(di, DEAL_ENTRY) == DEAL_ENTRY_IN)
         { inPx = HistoryDealGetDouble(di, DEAL_PRICE); inT = (datetime)HistoryDealGetInteger(di, DEAL_TIME); type = HistoryDealGetInteger(di, DEAL_TYPE); break; }
      }
      double dir = type == DEAL_TYPE_BUY ? 1 : -1;
      double outPx = HistoryDealGetDouble(dl, DEAL_PRICE);
      double R = (outPx - inPx) * dir / posRisk[k];
      long rs = HistoryDealGetInteger(dl, DEAL_REASON);
      string reason = rs == DEAL_REASON_SL ? "stop" : rs == DEAL_REASON_TP ? "target" : rs == DEAL_REASON_EXPERT ? "time" : "end_of_data";
      int n = ArraySize(RList); ArrayResize(RList, n + 1); RList[n] = R;
      if(fh != INVALID_HANDLE)
         FileWrite(fh, TimeToString(inT), TimeToString((datetime)HistoryDealGetInteger(dl, DEAL_TIME)), dir > 0 ? "buy" : "sell",
                   inPx, outPx, posRisk[k], DoubleToString(R, 3), reason, HistoryDealGetDouble(dl, DEAL_PROFIT), posWhy[k]);
   }
   if(fh != INVALID_HANDLE) FileClose(fh);
}

double OnTester()
{
   Collect();
   int n = ArraySize(RList);
   if(n == 0) { Print("STATS trades=0"); return 0; }
   double sum = 0, sw = 0, sl = 0, sq = 0; int w = 0, l = 0;
   for(int i = 0; i < n; i++) { sum += RList[i]; if(RList[i] > 0) { w++; sw += RList[i]; } else { l++; sl -= RList[i]; } }
   double mean = sum / n;
   for(int i = 0; i < n; i++) sq += (RList[i] - mean) * (RList[i] - mean);
   double sd = n > 1 ? MathSqrt(sq / (n - 1)) : 0;
   double payoff = (w > 0 && l > 0) ? (sw / w) / (sl / l) : 0;
   double be = payoff > 0 ? 100.0 / (1 + payoff) : 0;
   PrintFormat("STATS trades=%d win_rate=%.1f breakeven_wr=%.1f payoff=%.2f expectancy_r=%.3f total_r=%.1f t_stat=%.2f",
               n, 100.0 * w / n, be, payoff, mean, sum, sd > 0 ? mean / (sd / MathSqrt(n)) : 0);
   return mean;
}
