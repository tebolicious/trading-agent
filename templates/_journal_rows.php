<?php if (!$journal): ?><p class="empty">Nothing yet.</p><?php else: ?>
<table class="journal">
  <?php foreach ($journal as $j): ?>
  <tr class="lvl-<?= h($j['level']) ?>">
    <td class="t"><?= h(substr($j['created_at'], 5, 11)) ?></td>
    <td><span class="stage <?= h($j['stage']) ?>"><?= h($j['stage']) ?></span></td>
    <td class="sym"><?= h($j['symbol'] ?? '') ?></td>
    <td><?= h($j['message']) ?></td>
  </tr>
  <?php endforeach; ?>
</table>
<?php endif; ?>
