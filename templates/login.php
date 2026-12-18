<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Log in · Trading Agent</title>
<link rel="stylesheet" href="assets/style.css">
</head>
<body class="login">
<form method="post" class="card login-card">
  <div class="brand">EDGE<span>Trading Agent</span></div>
  <?php if ($error): ?><div class="flash err"><?= h($error) ?></div><?php endif; ?>
  <label>Password <input type="password" name="password" autofocus required></label>
  <button class="btn primary">Log in</button>
</form>
</body>
</html>
