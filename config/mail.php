<?php
// config/mail.php
return [
    // Mode développement : false = n'envoie pas, écrit dans storage/mails.log
    'enabled'    => true,

    'host'       => 'smtp.gmail.com',
    'port'       => 587,
    'username'   => 'anjarttianjara@gmail.com',
    'password'   => 'saxgsleppsrnqoto',
    'encryption' => 'tls',
    'from_email' => 'no-reply@cisco-kit.mg',
    'from_name'  => 'CISCO Kit Web',
    'app_url'    => 'http://localhost/cisco-kit-web/public',
];