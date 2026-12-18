//+------------------------------------------------------------------+
//| ImportCustomSymbol.mq5                                           |
//| Creates a custom symbol from a CSV exported from hist_candles so  |
//| the Strategy Tester can run on the agent's own history, offline.  |
//| CSV (in Terminal/Common/Files): ts,open,high,low,close,volume     |
//| ts = UTC unix seconds. Bars are loaded as-is (5m bars -> MT5      |
//| builds H1 etc. from them). Fixed spread in points.                |
//+------------------------------------------------------------------+
#property script_show_inputs
input string InpFile    = "usdjpy_m5.csv";
input string InpSymbol  = "USDJPY.hist";
input int    InpDigits  = 3;
input int    InpSpread  = 15;      // points (15 = 1.5 pips on JPY pairs)
input double InpContract = 1000;   // contract size (see note in LondonBreakoutEA)

void OnStart()
{
   if(!SymbolSelect(InpSymbol, false) && !CustomSymbolCreate(InpSymbol, "Agent"))
   {
      if(GetLastError() != 5304) { Print("create failed ", GetLastError()); return; } // 5304 = already exists
   }
   double pt = MathPow(10, -InpDigits);
   CustomSymbolSetInteger(InpSymbol, SYMBOL_DIGITS, InpDigits);
   CustomSymbolSetDouble(InpSymbol, SYMBOL_POINT, pt);
   CustomSymbolSetDouble(InpSymbol, SYMBOL_TRADE_TICK_SIZE, pt);
   CustomSymbolSetDouble(InpSymbol, SYMBOL_TRADE_CONTRACT_SIZE, InpContract);
   CustomSymbolSetInteger(InpSymbol, SYMBOL_TRADE_CALC_MODE, SYMBOL_CALC_MODE_FOREX);
   CustomSymbolSetInteger(InpSymbol, SYMBOL_TRADE_MODE, SYMBOL_TRADE_MODE_FULL);
   CustomSymbolSetString(InpSymbol, SYMBOL_CURRENCY_BASE, "USD");
   CustomSymbolSetString(InpSymbol, SYMBOL_CURRENCY_PROFIT, "USD");
   CustomSymbolSetString(InpSymbol, SYMBOL_CURRENCY_MARGIN, "USD");
   CustomSymbolSetDouble(InpSymbol, SYMBOL_VOLUME_MIN, 0.01);
   CustomSymbolSetDouble(InpSymbol, SYMBOL_VOLUME_STEP, 0.01);
   CustomSymbolSetDouble(InpSymbol, SYMBOL_VOLUME_MAX, 1000);
   CustomSymbolSetInteger(InpSymbol, SYMBOL_SPREAD_FLOAT, false);
   CustomSymbolSetInteger(InpSymbol, SYMBOL_SPREAD, InpSpread);
   CustomSymbolSetInteger(InpSymbol, SYMBOL_TRADE_STOPS_LEVEL, 0);
   CustomSymbolSetInteger(InpSymbol, SYMBOL_FILLING_MODE, SYMBOL_FILLING_FOK | SYMBOL_FILLING_IOC);

   int h = FileOpen(InpFile, FILE_READ | FILE_CSV | FILE_ANSI | FILE_COMMON, ',');
   if(h == INVALID_HANDLE) { Print("cannot open ", InpFile, " err ", GetLastError()); return; }
   MqlRates buf[];
   ArrayResize(buf, 50000);
   int n = 0, total = 0;
   while(!FileIsEnding(h))
   {
      long ts = (long)StringToInteger(FileReadString(h));
      if(ts <= 0) break;
      buf[n].time = (datetime)ts;
      buf[n].open = StringToDouble(FileReadString(h));
      buf[n].high = StringToDouble(FileReadString(h));
      buf[n].low = StringToDouble(FileReadString(h));
      buf[n].close = StringToDouble(FileReadString(h));
      buf[n].tick_volume = MathMax(1, (long)StringToInteger(FileReadString(h)));
      buf[n].real_volume = 0;
      buf[n].spread = InpSpread;
      n++;
      if(n == 50000)
      {
         if(CustomRatesUpdate(InpSymbol, buf) < 0) Print("update failed ", GetLastError());
         total += n; n = 0;
      }
   }
   FileClose(h);
   if(n > 0) { ArrayResize(buf, n); if(CustomRatesUpdate(InpSymbol, buf) < 0) Print("update failed ", GetLastError()); total += n; }
   PrintFormat("IMPORT DONE %s: %d bars", InpSymbol, total);
}
