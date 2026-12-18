<?php
$reviews = TA\Db::all('SELECT * FROM reviews ORDER BY id DESC LIMIT 20');
?>
<section class="card">
  <div class="card-head">
    <h2>Claude performance reviews</h2>
    <form method="post" onsubmit="this.querySelector('button').textContent='Claude is reviewing… (≈1 min)'"><?= csrf() ?><input type="hidden" name="action" value="review"><input type="hidden" name="back" value="reviews"><button class="btn">Write review now</button></form>
  </div>
  <p class="muted">Weekly, Claude reads the trades, journal and strategy stats and writes a coaching review with testable improvement ideas. Claude advises; the rules and the backtester decide.</p>
  <?php if (!$reviews): ?><p class="empty">No reviews yet. They are written by <code>php bin/review.php</code> (weekly cron).</p><?php endif; ?>
  <?php foreach ($reviews as $r): ?>
    <article class="review">
      <div class="muted"><?= h($r['created_at']) ?> UTC</div>
      <pre><?= h($r['content']) ?></pre>
    </article>
  <?php endforeach; ?>
</section>
