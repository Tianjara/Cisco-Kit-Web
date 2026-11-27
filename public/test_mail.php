<?php
require dirname(__DIR__).'/app/bootstrap.php';

$ok = send_mail('anjarttianjara@gmail.com', 'Test CISCO', '<p>Ceci est un test réel.</p>');
var_dump($ok);