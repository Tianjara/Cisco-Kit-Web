<?php
// app/mailer.php

/**
 * Envoi d'e-mail via SMTP natif (sans PHPMailer).
 * - Mode dev (enabled=false) : écrit dans storage/mails.log
 * - Mode prod : SMTP avec STARTTLS/SSL + AUTH optionnelle
 */
function send_mail(string $to, string $subject, string $htmlBody, string $altBody = ''): bool
{
    $cfg = require dirname(__DIR__).'/config/mail.php';

    /* --- Mode développement : log fichier au lieu d'envoi --- */
    if (array_key_exists('enabled', $cfg) && empty($cfg['enabled'])) {
        $dir = dirname(__DIR__).'/storage';
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $log  = "=== ".date('Y-m-d H:i:s')." ===\n";
        $log .= "To      : $to\n";
        $log .= "Subject : $subject\n";
        $log .= str_repeat('-', 60)."\n";
        $log .= strip_tags($htmlBody)."\n";
        $log .= str_repeat('=', 60)."\n\n";
        @file_put_contents($dir.'/mails.log', $log, FILE_APPEND);
        return true;
    }

    $host    = $cfg['host'];
    $port    = (int) $cfg['port'];
    $user    = $cfg['username']   ?? '';
    $pass    = $cfg['password']   ?? '';
    $secure  = strtolower($cfg['encryption'] ?? 'tls');
    $from    = $cfg['from_email'];
    $fromNam = $cfg['from_name'];

    $boundary = 'b'.md5(uniqid((string) mt_rand(), true));
    $headers  = "From: =?UTF-8?B?".base64_encode($fromNam)."?= <{$from}>\r\n";
    $headers .= "MIME-Version: 1.0\r\n";
    $headers .= "Content-Type: multipart/alternative; boundary=\"{$boundary}\"\r\n";

    $body  = "--{$boundary}\r\n";
    $body .= "Content-Type: text/plain; charset=UTF-8\r\n";
    $body .= "Content-Transfer-Encoding: 8bit\r\n\r\n";
    $body .= ($altBody ?: strip_tags($htmlBody))."\r\n\r\n";
    $body .= "--{$boundary}\r\n";
    $body .= "Content-Type: text/html; charset=UTF-8\r\n";
    $body .= "Content-Transfer-Encoding: 8bit\r\n\r\n";
    $body .= $htmlBody."\r\n\r\n";
    $body .= "--{$boundary}--\r\n";

    $hostPrefix = ($secure === 'ssl') ? 'ssl://' : '';
    $socket = @fsockopen($hostPrefix.$host, $port, $errno, $errstr, 15);
    if (!$socket) {
        error_log("SMTP connect failed: $errno $errstr");
        return false;
    }
    stream_set_timeout($socket, 15);

    $read = function () use ($socket): string {
        $data = '';
        while (($line = fgets($socket, 515)) !== false) {
            $data .= $line;
            if (isset($line[3]) && $line[3] === ' ') break;
        }
        return $data;
    };
    $cmd = function (string $c, array $expect) use ($socket, $read): bool {
        fwrite($socket, $c."\r\n");
        $resp = $read();
        foreach ($expect as $code) {
            if (str_starts_with($resp, (string) $code)) return true;
        }
        error_log("SMTP cmd failed [$c]: $resp");
        return false;
    };

    if (!str_starts_with($read(), '220')) { fclose($socket); return false; }
    $ehlo = 'EHLO '.gethostname();
    if (!$cmd($ehlo, [250])) { fclose($socket); return false; }

    if ($secure === 'tls') {
        if (!$cmd('STARTTLS', [220])) { fclose($socket); return false; }
        if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            fclose($socket); return false;
        }
        if (!$cmd($ehlo, [250])) { fclose($socket); return false; }
    }

    /* --- AUTH seulement si un user est configuré (MailHog n'en a pas) --- */
    if ($user !== '') {
        if (!$cmd('AUTH LOGIN', [334])) { fclose($socket); return false; }
        if (!$cmd(base64_encode($user), [334])) { fclose($socket); return false; }
        if (!$cmd(base64_encode($pass), [235])) { fclose($socket); return false; }
    }

    if (!$cmd("MAIL FROM:<{$from}>", [250])) { fclose($socket); return false; }
    if (!$cmd("RCPT TO:<{$to}>", [250, 251])) { fclose($socket); return false; }
    if (!$cmd('DATA', [354])) { fclose($socket); return false; }

    $data = $headers."Subject: =?UTF-8?B?".base64_encode($subject)."?=\r\n"
          ."To: <{$to}>\r\n"
          ."Date: ".date('r')."\r\n"
          ."Message-ID: <".uniqid()."@cisco-kit>\r\n\r\n"
          .$body."\r\n.";
    if (!$cmd($data, [250])) { fclose($socket); return false; }
    $cmd('QUIT', [221]);
    fclose($socket);
    return true;
}