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

namespace App\Auth;

use App\Lib\Mail;
use App\Models\Accounts;
use Pinga\Auth\Role;
use RobThree\Auth\Providers\Qr\BaconQrCodeProvider;
use RobThree\Auth\TwoFactorAuth;

// Foundry authentication workflows using Pinga Auth (MIT).
final class Auth
{
    private ?array $identity = null;

    public static function create(string $email, string $username, string $password): void
    {
        $confirmation = [];
        $id = auth()->register($email, $password, $username, static function ($selector, $token) use (&$confirmation) {
            $confirmation = [$selector, $token];
        });
        auth()->admin()->addRoleForUserById($id, Role::COLLABORATOR);
        self::sendLink('confirm-email', 'Verify your Credena email', 'verify.email', $email, ...$confirmation);
    }

    public static function resendVerification(string $email): void
    {
        auth()->resendConfirmationForEmail($email, static function ($selector, $token) use ($email) {
            self::sendLink('confirm-email', 'Verify your Credena email', 'verify.email', $email, $selector, $token);
        });
    }

    public static function forgotPassword(string $email): void
    {
        auth()->forgotPassword($email, static function ($selector, $token) use ($email) {
            self::sendLink('reset-password', 'Reset your Credena password', 'reset.password', $email, $selector, $token);
        }, 3600, 1);
    }

    public static function login(string $email, string $password, bool $remember, string $code): void
    {
        $accounts = new Accounts(pdo());
        auth()->login($email, $password, $remember ? 60 * 60 * 24 * 28 : null,
            static function ($id) use ($accounts, $code): bool {
                $account = $accounts->account((int) $id);
                if (!$account || !Accounts::active($account) || $account['auth_method'] === 'webauthn') {
                    return false;
                }
                if ($account['auth_method'] !== '2fa') {
                    return true;
                }
                auth()->throttle(['credena-totp', $id], 5, 300, 2);
                $secret = (string) $account['tfa_secret'];
                return $secret !== '' && preg_match('/^\d{6}$/D', $code)
                    && self::totp()->verifyCode($secret, $code, 1, null, $step)
                    && $accounts->useTotpStep((int) $id, $secret, $step);
            });
        $accounts->audit((int) auth()->getUserId(), 'user.login');
    }

    public static function totp(): TwoFactorAuth
    {
        return new TwoFactorAuth(issuer: 'Credena', qrcodeprovider: new BaconQrCodeProvider(format: 'svg'));
    }

    public static function logout(): void
    {
        auth()->logOut();
        unset($_SESSION['csrf'], $_SESSION['webauthn_login'], $_SESSION['webauthn_registration'], $_SESSION['totp_setup'], $_SESSION['share_link']);
        session_regenerate_id(true);
    }

    public function user(): array
    {
        if ($this->identity !== null) {
            return $this->identity;
        }
        $id = auth()->getUserId();
        $account = $id ? (new Accounts(pdo()))->account((int) $id) : null;
        if ($account && (int) $account['force_logout'] > (int) ($_SESSION['auth_force_logout'] ?? 0)) {
            self::logout();
            $account = null;
        }
        $active = $account && Accounts::active($account);
        return $this->identity = [
            'id' => $account ? (int) $account['id'] : null,
            'username' => $account['username'] ?? null,
            'email' => $account['email'] ?? null,
            'active' => $active,
            'admin' => $active && (int) $account['roles_mask'] === Accounts::ADMIN,
        ];
    }

    private static function sendLink(string $template, string $subject, string $route, string $email, string $selector, string $token): void
    {
        $link = htmlspecialchars(url($route, [], ['selector' => $selector, 'token' => $token]), ENT_QUOTES, 'UTF-8');
        $body = file_get_contents(dirname(__DIR__, 2) . "/resources/views/auth/mail/$template.html");
        $body = strtr($body, ['{link}' => $link, '{app_name}' => 'Credena', '{user_first_name}' => 'there']);
        if (!Mail::send($subject, $body, [
            'email' => envi('MAIL_FROM_ADDRESS'), 'name' => envi('MAIL_FROM_NAME', 'Credena'),
        ], ['email' => $email, 'name' => ''])) {
            throw new \RuntimeException('Authentication email delivery failed.');
        }
    }
}
