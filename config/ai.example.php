<?php
// Configuration indicative pour une future connexion à un fournisseur IA.
// L'assistant local reste utilisable sans clé API et sans connexion Internet.
return [
    'enabled' => false,
    'provider' => '',
    'api_key' => '', // À fournir uniquement dans un environnement serveur sécurisé.
    'model' => '',
];
