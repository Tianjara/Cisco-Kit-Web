<?php
// views/mail_reset.php — variables attendues : $name, $link
$name = $name ?? 'Utilisateur';
$link = $link ?? '#';
?>
<div style="font-family:Arial,sans-serif;max-width:560px;margin:0 auto;padding:24px;background:#f8fafc;border-radius:12px;">
  <div style="text-align:center;margin-bottom:24px;">
    <h1 style="color:#1e40af;margin:0;font-size:20px;">CISCO Kit Web</h1>
    <p style="color:#64748b;font-size:13px;margin:4px 0 0;">Gestion des kits scolaires</p>
  </div>
  <div style="background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:24px;">
    <p style="margin:0 0 16px;color:#0f172a;">Bonjour <strong><?= htmlspecialchars($name) ?></strong>,</p>
    <p style="color:#334155;line-height:1.6;margin:0 0 20px;">
      Vous avez demandé la réinitialisation de votre mot de passe. Cliquez sur le bouton ci-dessous.
      Ce lien est valable <strong>30 minutes</strong> et ne peut être utilisé qu'une seule fois.
    </p>
    <div style="text-align:center;margin:24px 0;">
      <a href="<?= htmlspecialchars($link) ?>"
         style="display:inline-block;background:#1d4ed8;color:#fff;text-decoration:none;padding:12px 24px;border-radius:8px;font-weight:bold;">
        Réinitialiser mon mot de passe
      </a>
    </div>
    <p style="color:#64748b;font-size:12px;line-height:1.6;margin:0;">
      Si vous n'êtes pas à l'origine de cette demande, ignorez cet e-mail.<br>
      Lien direct : <a href="<?= htmlspecialchars($link) ?>" style="color:#2563eb;"><?= htmlspecialchars($link) ?></a>
    </p>
  </div>
  <p style="text-align:center;color:#94a3b8;font-size:11px;margin-top:20px;">
    © <?= date('Y') ?> CISCO Midongy-Atsimo
  </p>
</div>