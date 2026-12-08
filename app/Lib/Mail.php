<?php

/*
 * Credena
 *
 * Copyright (c) 2026 Association NAMINGO
 * Copyright (c) 2026 Credena contributors
 *
 * Licensed under the GNU Affero General Public License v3.0.
 * See the LICENSE file distributed with this software for the full license text.
 *
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Lib;

use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\PHPMailer;

// SMTP transport adapted from Foundry (MIT).
final class Mail
{
    public static function send(string $subject, string $body, array $from, array $to, array $attachments = []): bool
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
            foreach ($attachments as $filename => [$bytes, $mime]) {
                $mail->addStringAttachment($bytes, $filename, PHPMailer::ENCODING_BASE64, $mime);
            }
            return $mail->send();
        } catch (Exception) {
            error_log('Credena could not deliver an email. Check the SMTP configuration.');
            return false;
        }
    }
}
