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

namespace App\Controllers;

use App\Auth\Auth;
use App\Lib\ReportMetadata;
use App\Models\Accounts;
use DI\Container;
use Pinga\Auth\TooManyRequestsException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

// Foundry's profile and security settings, without billing contact fields.
final class ProfileController extends Controller
{
    private ?\lbuchs\WebAuthn\WebAuthn $webAuthn;

    public function __construct(Container $container)
    {
        parent::__construct($container);
        $this->webAuthn = envi('WEB_AUTHN_ENABLED') === 'true'
            ? new \lbuchs\WebAuthn\WebAuthn('Credena', envi('APP_DOMAIN')) : null;
    }

    public function index(Request $request, Response $response): Response
    {
        $id = (int) auth()->getUserId();
        $account = (new Accounts(pdo()))->account($id);
        $statement = pdo()->prepare('SELECT user_event, event_time, user_ip FROM users_audit WHERE user_id = ?
            ORDER BY event_time DESC LIMIT 12');
        $statement->execute([$id]);
        $setup = null;
        if (($request->getQueryParams()['totp'] ?? '') === 'setup' && $account['auth_method'] === 'password') {
            $totp = Auth::totp();
            $secret = $totp->createSecret();
            $_SESSION['totp_setup'] = ['secret' => $secret, 'expires' => time() + 600, 'id' => $id];
            $setup = ['secret' => $secret, 'qr' => $totp->getQRCodeImageAsDataUri($account['email'], $secret)];
        }
        unset($account['tfa_secret']);
        return view($response, 'profile.twig', [
            'account' => $account, 'audit' => $statement->fetchAll(), 'setup' => $setup,
            'passkeyEnabled' => $this->webAuthn !== null,
        ]);
    }

    public function rename(Request $request, Response $response): Response
    {
        try {
            $input = (array) $request->getParsedBody();
            $name = Accounts::username($input['username'] ?? null);
            (new Accounts(pdo()))->rename((int) auth()->getUserId(), $name, ReportMetadata::signatureInput($input));
            $_SESSION['auth_username'] = $name;
            flash('success', 'Profile updated.');
        } catch (\InvalidArgumentException $error) {
            flash('error', $error->getMessage());
        }
        return $response->withHeader('Location', route('profile'))->withStatus(303);
    }

    public function totp(Request $request, Response $response): Response
    {
        $data = (array) $request->getParsedBody();
        $id = (int) auth()->getUserId();
        $setup = $_SESSION['totp_setup'] ?? [];
        unset($_SESSION['totp_setup']);
        try {
            $account = (new Accounts(pdo()))->account($id);
            $secret = $setup['secret'] ?? '';
            $code = is_string($data['code'] ?? null) ? trim($data['code']) : '';
            $password = is_string($data['current_password'] ?? null) ? $data['current_password'] : '';
            if ($account['auth_method'] !== 'password' || ($setup['id'] ?? null) !== $id || ($setup['expires'] ?? 0) < time()
                || !auth()->reconfirmPassword($password) || !preg_match('/^\d{6}$/D', $code)
                || !Auth::totp()->verifyCode($secret, $code, 1, null, $step)) {
                throw new \InvalidArgumentException('Confirm your password and the current authenticator code.');
            }
            $statement = pdo()->prepare("UPDATE users SET tfa_secret = ?, tfa_enabled = 1, tfa_last_step = ?, auth_method = '2fa'
                WHERE id = ? AND auth_method = 'password'");
            $statement->execute([$secret, $step, $id]);
            if (!$statement->rowCount()) {
                throw new \InvalidArgumentException('Your sign-in method already changed.');
            }
            auth()->logOutEverywhere();
            flash('success', 'Authenticator enabled. Sign in with your password and a fresh code.');
            return $response->withHeader('Location', route('login'))->withStatus(303);
        } catch (\InvalidArgumentException | TooManyRequestsException) {
            flash('error', 'Authenticator setup could not be confirmed. Start setup again.');
            return $response->withHeader('Location', route('profile'))->withStatus(303);
        }
    }

    public function logoutElsewhere(Request $request, Response $response): Response
    {
        auth()->logOutEverywhereElse();
        flash('success', 'Other sessions were signed out.');
        return $response->withHeader('Location', route('profile'))->withStatus(303);
    }
    public function getRegistrationChallenge(Request $request, Response $response)
    {
        global $container;

        if ($this->webAuthn === null || (new Accounts(pdo()))->account((int) auth()->getUserId())['auth_method'] === '2fa') {
            $response->getBody()->write(json_encode(['success' => false, 'msg' => 'WebAuthn is disabled.']));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(404);
        }

        $userName = $_SESSION['auth_username'];
        $userEmail = $_SESSION['auth_email'];
        $userId = $_SESSION['auth_user_id'];
        $registrations = $container->get('db')->select(
            'SELECT credential_id FROM users_webauthn WHERE user_id = ?',
            [$userId]
        ) ?: [];
        $credentialIds = [];
        foreach ($registrations as $registration) {
            $credentialId = base64_decode($registration['credential_id'], true);
            if ($credentialId !== false) {
                $credentialIds[] = $credentialId;
            }
        }

        $hexUserId = dechex($userId);
        // Ensure even length for the hexadecimal string
        if(strlen($hexUserId) % 2 != 0){
            $hexUserId = '0' . $hexUserId;
        }
        $createArgs = $this->webAuthn->getCreateArgs(\hex2bin($hexUserId), $userEmail, $userName, 60*5, 'preferred', 'required', null, $credentialIds);

        $response->getBody()->write(json_encode($createArgs));
        $_SESSION['webauthn_registration'] = [
            'challenge' => ($this->webAuthn->getChallenge())->getBinaryString(),
            'user_id' => $userId,
            'expires_at' => time() + 300
        ];
        
        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Cache-Control', 'no-store');
    }

    public function verifyRegistration(Request $request, Response $response)
    {
        global $container;

        try {
            if ($this->webAuthn === null || (new Accounts(pdo()))->account((int) auth()->getUserId())['auth_method'] === '2fa') {
                throw new \RuntimeException('WebAuthn is disabled.');
            }

            $ceremony = $_SESSION['webauthn_registration'] ?? null;
            unset($_SESSION['webauthn_registration']);

            $userName = $_SESSION['auth_username'];
            $userEmail = $_SESSION['auth_email'];
            $userId = $_SESSION['auth_user_id'];
            if (
                !is_array($ceremony)
                || (int) ($ceremony['user_id'] ?? 0) !== (int) $userId
                || (int) ($ceremony['expires_at'] ?? 0) < time()
            ) {
                throw new \RuntimeException('WebAuthn registration challenge is invalid or expired.');
            }

            $data = json_decode((string) $request->getBody(), null, 32, JSON_THROW_ON_ERROR);
            if (!is_string($data->password ?? null) || !auth()->reconfirmPassword($data->password)) {
                throw new \RuntimeException('Confirm your current password.');
            }

            // Decode the incoming data
            $clientDataJSON = validateWebAuthnClientData((string) ($data->clientDataJSON ?? ''));
            $attestationObject = base64_decode((string) ($data->attestationObject ?? ''), true);
            if ($attestationObject === false) {
                throw new \InvalidArgumentException('Invalid WebAuthn attestation data.');
            }

            // Retrieve the challenge from the session
            $challenge = $ceremony['challenge'];

            // Process the WebAuthn response
            $credential = $this->webAuthn->processCreate($clientDataJSON, $attestationObject, $challenge, true, true, false);
            if (strlen($credential->credentialId) > 1023) {
                throw new \RuntimeException('WebAuthn credential ID is too long.');
            }

            // add user infos
            $credential->userId = $userId;
            $credential->userName = $userEmail;
            $credential->userDisplayName = $userName;

            // Store the credential data in the database
            $db = $container->get('db');
            $counter = is_null($credential->signatureCounter) ? 0 : $credential->signatureCounter;
            $credentialId = base64_encode($credential->credentialId);
            if ($db->selectValue('SELECT id FROM users_webauthn WHERE credential_id = ? LIMIT 1', [$credentialId])) {
                throw new \RuntimeException('This WebAuthn credential is already registered.');
            }

            $db->beginTransaction();
            try {
                $db->insert(
                    'users_webauthn',
                    [
                        'user_id' => $userId,
                        'credential_id' => $credentialId,
                        'public_key' => $credential->credentialPublicKey,
                        'attestation_object' => base64_encode($attestationObject),
                        'user_agent' => mb_strcut($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 512),
                        'sign_count' => $counter
                    ]
                );
                $update = pdo()->prepare("UPDATE users SET auth_method = 'webauthn' WHERE id = ? AND auth_method IN ('password', 'webauthn')");
                $update->execute([$userId]);
                $method = (new Accounts(pdo()))->account((int) $userId)['auth_method'];
                if ($method !== 'webauthn') {
                    throw new \RuntimeException('Your sign-in method changed.');
                }
                $db->commit();
            } catch (\Throwable $e) {
                $db->rollBack();
                throw $e;
            }

            auth()->logOutEverywhere();
            $msg = 'Passkey registered. Sign in again with your passkey.';
            if ($credential->rootValid === false) {
                $msg = 'Registration ok, but certificate does not match any of the selected root ca.';
            }

            $return = new \stdClass();
            $return->success = true;
            $return->msg = $msg;

            // Send success response
            $response->getBody()->write(json_encode($return));
            return $response->withHeader('Content-Type', 'application/json');
        } catch (\Throwable $e) {
            // Handle error, return an appropriate response
            $response->getBody()->write(json_encode(['success' => false, 'msg' => 'Passkey registration failed. Check your password and try again.']));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }
    }

}
