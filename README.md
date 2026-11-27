# CISCO Kit Web — version 2

Application web de gestion des stocks et de suivi des distributions de kits scolaires pour la CISCO Midongy-Atsimo. Projet PHP natif / PDO / MySQL ou MariaDB, sans dépendance Composer, compatible avec Laragon et PHP 8.3.

## Nouveautés de la version 2

- Identité visuelle institutionnelle : bleu, blanc, navigation améliorée et interface responsive.
- Mode sombre / clair avec préférence enregistrée par utilisateur.
- Recherche globale dans les établissements, les types de kits, les distributions et (pour l'administrateur) les utilisateurs. Raccourci `Ctrl + K`.
- Photo de profil de l'utilisateur connecté et photo facultative pour chaque type de kit (JPG, PNG, WebP, 2 Mo maximum).
- Centre de notifications personnelles : nouvelles distributions et alertes de seuil de stock, avec marquage comme lu.
- Page « CISCO Intelligence » : diagnostic local des stocks et indicateurs. Elle ne contacte aucun service externe et ne prétend pas être un chatbot IA génératif.
- Fiche de distribution imprimable, avec possibilité d'utiliser « Enregistrer au format PDF » dans la fenêtre d'impression du navigateur.
- Export CSV existant, ouvrable avec Excel.
- Profil personnel : nom, adresse e-mail, photo et changement de mot de passe avec vérification du mot de passe actuel.
- Conservation des fonctionnalités précédentes : authentification, rôles, établissements, kits, entrées de stock, distributions transactionnelles, rapports et journal d'audit.

## Installation / mise à jour avec Laragon

### A. Mise à jour d'une installation CISCO Kit Web déjà utilisée (recommandé)

1. Arrêter toute opération de saisie dans l'application.
2. Faire une sauvegarde de la base `cisco_kits` depuis phpMyAdmin ou l'outil de sauvegarde MySQL de votre choix.
3. Copier l'ancien dossier `cisco-kit-web` ailleurs comme sauvegarde.
4. Remplacer les fichiers de l'ancien dossier par ceux de cette version 2. Ne pas toucher au dossier `teezy-tech-market`.
5. Dans phpMyAdmin, sélectionner la base `cisco_kits`, puis importer **une seule fois** le fichier `database/upgrade_v2.sql`.
   - Ce script ajoute les colonnes de thème et d'images et crée la table des notifications.
   - Ne pas exécuter ce script une deuxième fois sur la même base : les commandes `ALTER TABLE` ajoutent des colonnes qui existent déjà après la première exécution.
6. Vérifier dans `config/config.php` les paramètres de connexion MySQL. Par défaut : `127.0.0.1`, port `3306`, base `cisco_kits`, utilisateur `root`, mot de passe vide.
7. Démarrer Apache et MySQL dans Laragon, puis ouvrir `http://cisco-kit-web.test` (ou `http://localhost/cisco-kit-web/public/`).
8. Se connecter avec les comptes existants. Les utilisateurs, établissements, kits, stocks et distributions ne sont pas supprimés par la migration.

### B. Nouvelle installation

1. Extraire `cisco-kit-web` dans `C:\laragon\www\cisco-kit-web`.
2. Démarrer Apache et MySQL depuis Laragon.
3. Importer `database/schema.sql` dans phpMyAdmin. Ce script crée la base `cisco_kits` et toutes les tables de la version 2.
4. Vérifier `config/config.php` et ouvrir `http://cisco-kit-web.test`.
5. Identifiants initiaux : `admin` / `Admin@2026`. Changer immédiatement ce mot de passe depuis **Mon profil**.

## Fonctionnalités principales

### Gestion
- Établissements : code, nom, commune, fokontany, niveau, responsable et coordonnées.
- Catalogue des kits : référence, désignation, description, unité, seuil minimum, photo et quantité disponible.
- Stock : enregistrement des entrées et journal des mouvements.
- Distribution multi-kits : contrôle du stock, transaction SQL, décrément automatique et historique.
- Utilisateurs : rôles administrateur, gestionnaire et consultation.

### Pilotage
- Tableau de bord et alertes de stock.
- Recherche globale multi-entités.
- Notifications personnelles.
- Rapports filtrés par période et export CSV compatible Excel.
- Fiche de distribution imprimable / export PDF via le navigateur.
- Diagnostic local « CISCO Intelligence ».

## Assistant IA : état actuel

L'assistant intégré en version 2 effectue des analyses déterministes directement sur MySQL (seuils de stock, quantités et conseils généraux). Il n'utilise pas de modèle génératif et n'envoie aucune donnée à l'extérieur. Une future connexion à une API IA est volontairement désactivée par défaut ; `config/ai.example.php` documente les paramètres indicatifs. Ne jamais placer une clé API dans un fichier public ou dans le dépôt partagé.

## Photos et fichiers

Les photos sont enregistrées sous `public/uploads/users` et `public/uploads/kits`. Formats autorisés : JPEG, PNG et WebP ; taille maximale : 2 Mo. Le dossier `public/uploads/.htaccess` désactive l'indexation et bloque l'accès direct aux extensions PHP sur les serveurs Apache compatibles. Pour une installation de production, compléter ces protections au niveau du serveur et sauvegarder régulièrement le dossier `public/uploads`.

## Environnement requis

- Laragon avec Apache et MySQL/MariaDB.
- PHP 8.2 ou supérieur, extensions `pdo` et `pdo_mysql` activées.
- MySQL 8+ ou MariaDB 10.5+.
- Navigateur récent avec JavaScript activé.

## Vérifications et limites

Les fichiers PHP de cette livraison doivent être contrôlés avec `php -l` après toute modification. La connexion MySQL, les téléversements, les droits réels et les opérations de bout en bout doivent être testés sur le Laragon de la machine cible : aucun serveur MySQL de cette machine n'est accessible depuis l'environnement de préparation.

Avant un déploiement réel à la CISCO : valider les circuits officiels, la nomenclature des kits, les documents et signatures attendus ; tester avec des utilisateurs ; configurer HTTPS, sauvegardes et restauration ; contrôler les droits d'accès ; remplacer les comptes et données fictives. Cette application n'est pas homologuée par l'administration.

## Données de démonstration

`database/demo_data.sql` contient des établissements et des types de kits fictifs destinés uniquement aux essais. Ne pas les présenter comme des données ou statistiques officielles de la CISCO.
