<?php

namespace App\Lib;

use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\PHPMailer;

// SMTP transport adapted from Foundry (MIT).
final class Mail
{
    public static function send(string $subject, string $body, array $from, array $to): bool
    {
        if (envi('MAIL_DRIVER') !== 'smtp') {
            return false;
        }

        $mail = new PHPMailer(true);
        try {
            $mail->isSMTP();
            $mail->CharSet = PHPMailer::CHARSET_UTF8;
            $mail->Host = envi('MAIL_HOST', 'localhost');
            $mail->Port = (int) envi('MAIL_PORT', 587);
            $mail->Username = envi('MAIL_USERNAME', '');
            $mail->Password = envi('MAIL_PASSWORD', '');
            $mail->SMTPAuth = $mail->Username !== '';
            $mail->SMTPSecure = envi('MAIL_ENCRYPTION', 'tls');
            $mail->Timeout = 10;
            $mail->setFrom($from['email'], $from['name']);
            $mail->addAddress($to['email'], $to['name']);
            $mail->isHTML(true);
            $mail->Subject = $subject;
            $mail->Body = $body;
            return $mail->send();
        } catch (Exception) {
            error_log('Credena could not deliver an authentication email. Check the SMTP configuration.');
            return false;
        }
    }
}
