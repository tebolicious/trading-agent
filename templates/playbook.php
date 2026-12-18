<section class="card prose">
  <h2>How this agent trades</h2>
  <p>Trading is a skill, not gambling: pattern recognition with a fixed set of rules, executed with discipline. This page maps the principles to what the code actually does.</p>

  <h3>EDGE</h3>
  <table>
    <tr><th>Expectancy</th><td>Every strategy is measured in R (multiples of the amount risked). Expectancy = win% × avg win − loss% × avg loss. Only strategies with positive expectancy on <em>unseen</em> data are allowed to trade.</td></tr>
    <tr><th>Discipline</th><td>The agent cannot break its rules: fixed % risk per trade, max open trades, max trades per day, daily loss limit, leverage cap.</td></tr>
    <tr><th>Game plan</th><td>Each strategy defines its entry, stop and target <em>before</em> the trade. Minimum reward:risk is enforced.</td></tr>
    <tr><th>Emotional control</th><td>No revenge trading: a losing streak stops trading for the day. A kill switch is always one click away.</td></tr>
  </table>

  <h3>IPDE, on every closed candle</h3>
  <ol>
    <li><b>Identify</b>: form a bias: trend up, trend down, or range (EMAs, ADX).</li>
    <li><b>Predict</b>: does a known pattern appear (pullback, breakout, range reversion)? Where is it likely to go, and where is the idea wrong (stop)?</li>
    <li><b>Decide</b>: the risk manager checks every rule and sizes the position so that hitting the stop loses exactly the planned amount.</li>
    <li><b>Execute</b>: the order goes in with stop loss and take profit attached. The full thesis is saved with the trade.</li>
  </ol>

  <h3>Continuous learning loop</h3>
  <ol>
    <li><b>Learn</b> markets and charts: candles for 15m / 1h are stored for every pair in the watchlist.</li>
    <li><b>Strategy with an edge</b>: the nightly optimizer tests every strategy × parameter set on 70% of history…</li>
    <li><b>Demo test</b>: …and validates on the remaining 30%. Survivors trade on the paper account.</li>
    <li><b>Risk management</b>: same rules in backtest, paper and live.</li>
    <li><b>Track &amp; journal</b>: every decision, including trades <em>not</em> taken, is in the journal.</li>
    <li><b>Improve</b>: strategies are re-optimized nightly and retired if live results turn negative; Claude writes a weekly review with testable ideas.</li>
  </ol>

  <h3>Win rate vs reward:risk — a 40–45% win rate can be profitable</h3>
  <p>A strategy does not need to win most of its trades. It is profitable when its winners are bigger than its losers by enough:
    it makes money exactly when <b>win rate &gt; 1 ÷ (1 + average win ÷ average loss)</b>. Every test in this app shows both numbers.</p>
  <table>
    <tr><th>Average win : average loss</th><th>Break-even win rate</th><th>So 40–45% wins is…</th></tr>
    <tr><td>1 : 1</td><td>50%</td><td class="neg">losing</td></tr>
    <tr><td>1.5 : 1</td><td>40%</td><td>break-even to slightly profitable</td></tr>
    <tr><td>2 : 1</td><td>33.3%</td><td class="pos">profitable</td></tr>
    <tr><td>3 : 1</td><td>25%</td><td class="pos">clearly profitable</td></tr>
  </table>
  <p>Example: 100 trades risking R100, 45 wins at R200 and 55 losses at R100 = +R9,000 − R5,500 = <b>+R3,500</b> (+0.35R per trade) before costs.
    Costs (spread) shrink every win and enlarge every loss, which is why the tests include them.</p>
  <p>Expectancy examples:</p>
  <table>
    <tr><th>Win rate</th><th>Reward:Risk</th><th>Expectancy per trade</th></tr>
    <tr><td>70%</td><td>1 : 1</td><td>0.7×1 − 0.3×1 = <b>+0.40R</b></td></tr>
    <tr><td>50%</td><td>2 : 1</td><td>0.5×2 − 0.5×1 = <b>+0.50R</b></td></tr>
    <tr><td>35%</td><td>3 : 1</td><td>0.35×3 − 0.65×1 = <b>+0.40R</b></td></tr>
    <tr><td>70%</td><td>0.3 : 1</td><td>0.7×0.3 − 0.3×1 = <b class="neg">−0.09R</b> (high win rate, still loses)</td></tr>
  </table>

  <h3>Before real money</h3>
  <p>Run on paper for at least 1–3 months and 50+ trades. If the live expectancy is still positive, move to an OANDA <b>practice</b> account (real broker fills, fake money). Only after that, consider a small live account. The software refuses live orders unless <code>allow_live_money</code> is set in the config file.</p>
</section>
