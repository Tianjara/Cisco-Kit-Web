<?php $theme = user()['theme'] ?? 'light'; ?>
<!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>404 · Page introuvable · CISCO Kit</title>
<link rel="stylesheet" href="assets/style.css">
</head>
<body class="theme-<?= htmlspecialchars($theme, ENT_QUOTES, 'UTF-8') ?>">
<div class="error-shell">
  <div class="error-card">
    <div class="error-code">404</div>
    <h1>Page introuvable</h1>
    <p>La page demandée n'existe pas ou a été déplacée.</p>
    <a class="btn primary" href="index.php">Retour à l'accueil</a>
  </div>
</div>
</body>
</html>