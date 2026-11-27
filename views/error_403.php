<?php $theme = user()['theme'] ?? 'light'; ?>
<!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>403 · Accès refusé · CISCO Kit</title>
<link rel="stylesheet" href="assets/style.css">
</head>
<body class="theme-<?= htmlspecialchars($theme, ENT_QUOTES, 'UTF-8') ?>">
<div class="error-shell">
  <div class="error-card">
    <div class="error-code">403</div>
    <h1>Accès refusé</h1>
    <p>Vous n'avez pas les droits nécessaires pour accéder à cette page.</p>
    <a class="btn primary" href="index.php">Retour au tableau de bord</a>
  </div>
</div>
</body>
</html>