# Vérification de la version 2.0

- Syntaxe PHP vérifiée avec `php -l` sur tous les fichiers PHP du projet : aucune erreur de syntaxe détectée.
- Contrôle statique effectué sur les points d'entrée des nouvelles fonctions : recherche globale, thème persistant, profil, notifications, diagnostic local, fiche imprimable et téléversement d'images.
- Le client MySQL/MariaDB n'est pas disponible dans l'environnement de préparation ; les scénarios SQL et le parcours complet HTTP ne peuvent donc pas être déclarés testés ici.
- Après installation sur Laragon, exécuter la migration `database/upgrade_v2.sql` une seule fois sur une sauvegarde, puis tester les fonctionnalités avec des comptes de chaque rôle.
