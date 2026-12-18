<?php
$stage = $_GET['stage'] ?? '';
$showDebug = !empty($_GET['debug']);
$where = [];
$args = [];
if ($stage !== '') {
    $where[] = 'stage = ?';
    $args[] = $stage;
}
if (!$showDebug) {
    $where[] = "level <> 'debug'";
}
$journal = TA\Db::all('SELECT * FROM journal' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY id DESC LIMIT 400', $args);
$stages = ['identify', 'predict', 'decide', 'execute', 'manage', 'learn', 'system'];
?>
<section class="card">
  <div class="card-head">
    <h2>Journal</h2>
    <form method="get" class="filters">
      <input type="hidden" name="page" value="journal">
      <select name="stage" onchange="this.form.submit()">
        <option value="">All stages</option>
        <?php foreach ($stages as $s): ?><option <?= $s === $stage ? 'selected' : '' ?>><?= $s ?></option><?php endforeach; ?>
      </select>
      <label class="check"><input type="checkbox" name="debug" value="1" <?= $showDebug ? 'checked' : '' ?> onchange="this.form.submit()"> show every bar check</label>
    </form>
  </div>
  <p class="muted">Every step of Identify → Predict → Decide → Execute is recorded, including trades the agent decided <b>not</b> to take and why.</p>
  <?php require TA_ROOT . '/templates/_journal_rows.php'; ?>
</section>
