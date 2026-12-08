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

namespace App\Controllers\Auth;

use App\Auth\Auth;
use App\Controllers\Controller;
use App\Lib\Input;
use App\Models\Accounts;
use Pinga\Auth\AttemptCancelledException;
use Pinga\Auth\ConfirmationRequestNotFound;
use Pinga\Auth\EmailNotVerifiedException;
use Pinga\Auth\InvalidEmailException;
use Pinga\Auth\InvalidPasswordException;
use Pinga\Auth\InvalidSelectorTokenPairException;
use Pinga\Auth\TokenExpiredException;
use Pinga\Auth\TooManyRequestsException;
use Pinga\Auth\UserAlreadyExistsException;
use Pinga\Session\Session;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

// Form flows and optional WebAuthn adapted from Argora Foundry (MIT).
final class AuthController extends Controller
{
    private ?\lbuchs\WebAuthn\WebAuthn $webAuthn;

    public function __construct()
    {
        $this->webAuthn = envi('WEB_AUTHN_ENABLED') === 'true'
            ? new \lbuchs\WebAuthn\WebAuthn('Credena', envi('APP_DOMAIN')) : null;
    }

    public function createRegister(Request $request, Response $response): Response
    {
        if ($this->registrationEnabled()) {
            return view($response, 'auth/register.twig');
        }
        return view($response->withStatus(403), 'error.twig', ['message' => 'Self-registration is unavailable. Contact your administrator.']);
    }

    public function register(Request $request, Response $response): Response
    {
        if (!$this->registrationEnabled()) {
            return $this->createRegister($request, $response);
        }
        $data = (array) $request->getParsedBody();
        try {
            $email = Input::email($data['email'] ?? null);
            $name = Accounts::username($data['username'] ?? null);
            $password = $data['password'] ?? null;
            if (!is_string($password) || !checkPasswordComplexity($password)) {
                throw new \InvalidArgumentException('Use a strong password of 12–255 characters.');
            }
            Auth::create($email, $name, $password);
            flash('success', 'Check your email to confirm your address. An administrator will then approve access.');
            return $response->withHeader('Location', route('login'))->withStatus(303);
        } catch (\InvalidArgumentException $error) {
            $message = $error->getMessage();
        } catch (UserAlreadyExistsException | InvalidEmailException | InvalidPasswordException | TooManyRequestsException) {
            $message = 'Registration could not be completed. If you already have an account, try signing in.';
        } catch (\RuntimeException $error) {
            if ($error->getMessage() !== 'Authentication email delivery failed.') {
                throw $error;
            }
            $message = 'Verification email could not be delivered. Use Resend verification or contact your administrator.';
        }
        return view($response->withStatus(422), 'auth/register.twig', [
            'old' => array_intersect_key($data, array_flip(['email', 'username'])), 'formError' => $message,
        ]);
    }

    public function verifyEmailResend(Request $request, Response $response): Response
    {
        if ($request->getMethod() === 'GET') {
            return view($response, 'auth/resend.twig');
        }
        try {
            Auth::resendVerification(Input::email(((array) $request->getParsedBody())['email'] ?? null));
        } catch (\InvalidArgumentException | ConfirmationRequestNotFound | TooManyRequestsException | \RuntimeException) {
            // Show the same message for an unknown address or rate-limited request.
        }
        flash('success', 'If verification is pending, we’ll send a new email.');
        return $response->withHeader('Location', route('login'))->withStatus(303);
    }

    public function verifyEmail(Request $request, Response $response): Response
    {
        $data = $request->getMethod() === 'POST' ? (array) $request->getParsedBody() : $request->getQueryParams();
        $selector = is_string($data['selector'] ?? null) ? $data['selector'] : '';
        $token = is_string($data['token'] ?? null) ? $data['token'] : '';
        if ($request->getMethod() === 'GET') {
            return view($response, 'auth/confirm.twig', compact('selector', 'token'));
        }
        try {
            auth()->confirmEmail($selector, $token);
            flash('success', 'Email verified. Contact your administrator if your account still needs approval.');
        } catch (InvalidSelectorTokenPairException | TokenExpiredException | UserAlreadyExistsException | TooManyRequestsException) {
            flash('error', 'This verification link is invalid or expired. You can request another.');
        }
        return $response->withHeader('Location', route('login'))->withStatus(303);
    }

    public function createLogin(Request $request, Response $response): Response
    {
        global $container;
        if ($container->get('auth')->user()['active']) {
            return $response->withHeader('Location', route('home'))->withStatus(303);
        }
        return view($response, 'auth/login.twig', ['isWebaEnabled' => $this->webAuthn !== null, 'mailEnabled' => envi('MAIL_DRIVER') === 'smtp']);
    }

    public function login(Request $request, Response $response): Response
    {
        global $container;
        if ($container->get('auth')->user()['active']) {
            return $response->withHeader('Location', route('home'))->withStatus(303);
        }

        $data = (array) $request->getParsedBody();
        try {
            $email = Input::email($data['email'] ?? null);
            $password = $data['password'] ?? null;
            if (!is_string($password) || $password === '' || strlen($password) > 255) {
                throw new \InvalidArgumentException('Enter your email address and password.');
            }
            $code = is_string($data['code'] ?? null) ? trim($data['code']) : '';
            Auth::login($email, $password, ($data['remember'] ?? null) === 'remember', $code);
            return $response->withHeader('Location', route('home'))->withStatus(303);
        } catch (EmailNotVerifiedException) {
            $message = 'Verify your email address before signing in.';
        } catch (AttemptCancelledException) {
            $message = 'Check your authenticator code or passkey. An administrator must approve new accounts.';
        } catch (TooManyRequestsException) {
            $message = 'Too many sign-in attempts. Try again later.';
        } catch (\InvalidArgumentException | InvalidEmailException | InvalidPasswordException) {
            $message = 'The email address or password is incorrect.';
        }
        flash('error', $message);
        return $response->withHeader('Location', route('login'))->withStatus(303);
    }

    public function logout(Request $request, Response $response): Response
    {
        (new Accounts(pdo()))->audit((int) auth()->getUserId(), 'user.logout');
        Auth::logout();
        return $response->withHeader('Location', route('login'))->withStatus(303);
    }

    private function registrationEnabled(): bool
    {
        return envi('ALLOW_REGISTRATION', 'true') === 'true' && envi('MAIL_DRIVER') === 'smtp';
    }
    public function getLoginChallenge(Request $request, Response $response)
    {
        global $container;

        try {
            if ($this->webAuthn === null) {
                throw new \RuntimeException('WebAuthn is disabled.');
            }

            $data = json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR);
            $email = Input::email($data['email'] ?? null);
            auth()->throttle(['credena-passkey-challenge', get_client_ip()], 10, 300, 3);

            $db = $container->get('db');
            $userId = $db->selectValue(
                'SELECT id FROM users WHERE email = ? AND status = 0 AND verified = 1 AND panel_access = 1 AND auth_method = ?',
                [$email, 'webauthn']
            );

            $registrations = $userId
                ? ($db->select(
                    'SELECT credential_id FROM users_webauthn WHERE user_id = ?',
                    [$userId]
                ) ?: [])
                : [];

            $ids = [];
            $encodedIds = [];

            foreach ($registrations as $registration) {
                $id = base64_decode($registration['credential_id'], true);

                if ($id !== false && strlen($id) <= 1023) {
                    $ids[] = $id;
                    $encodedIds[] = $registration['credential_id'];
                }
            }

            /*
             * Return a plausible imaginary credential when the account or its
             * WebAuthn registration does not exist.
             */
            if (count($ids) === 0) {
                $dummySecret = (string) envi('WEBAUTHN_DUMMY_SECRET');

                if (strlen($dummySecret) < 32) {
                    throw new \RuntimeException('WebAuthn dummy secret is not configured.');
                }

                $dummyId = hash_hmac(
                    'sha512',
                    strtolower($email) . "\0" . envi('APP_DOMAIN'),
                    $dummySecret,
                    true
                );

                $ids = [$dummyId];
                $encodedIds = [base64_encode($dummyId)];
                $userId = 0;
            }

            $getArgs = $this->webAuthn->getGetArgs($ids, 60*5, true, true, true, true, true, 'required');

            $_SESSION['webauthn_login'] = [
                'challenge' => ($this->webAuthn->getChallenge())->getBinaryString(),
                'user_id' => $userId,
                'credential_ids' => $encodedIds,
                'expires_at' => time() + 300
            ];

            $response->getBody()->write(json_encode($getArgs));
            return $response
                ->withHeader('Content-Type', 'application/json')
                ->withHeader('Cache-Control', 'no-store');
        } catch (\Throwable $e) {
            error_log('WebAuthn challenge failed: ' . $e->getMessage());

            $response->getBody()->write(json_encode([
                'success' => false,
                'msg' => 'Unable to start WebAuthn login.'
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }
    }

    public function verifyLogin(Request $request, Response $response)
    {
        global $container;

        try {
            if ($this->webAuthn === null) {
                throw new \RuntimeException('WebAuthn is disabled.');
            }

            auth()->throttle(['credena-passkey-verify', get_client_ip()], 10, 300, 3);
            $ceremony = $_SESSION['webauthn_login'] ?? null;
            unset($_SESSION['webauthn_login']);
            if (
                !is_array($ceremony)
                || empty($ceremony['challenge'])
                || (int) ($ceremony['expires_at'] ?? 0) < time()
            ) {
                throw new \RuntimeException('WebAuthn login challenge is invalid or expired.');
            }

            $data = json_decode((string) $request->getBody(), null, 512, JSON_THROW_ON_ERROR);

            // Decode the incoming data
            $clientDataJSON = validateWebAuthnClientData((string) ($data->clientDataJSON ?? ''));
            $authenticatorData = base64_decode((string) ($data->authenticatorData ?? ''), true);
            $signature = base64_decode((string) ($data->signature ?? ''), true);
            $id = (string) ($data->id ?? '');
            $rawId = base64_decode($id, true);
            if ($authenticatorData === false || $signature === false || $rawId === false || strlen($rawId) > 1023) {
                throw new \InvalidArgumentException('Invalid WebAuthn assertion data.');
            }
            if (!in_array($id, $ceremony['credential_ids'] ?? [], true)) {
                throw new \RuntimeException('Credential was not allowed for this login.');
            }

            $db = $container->get('db');
            $credential = $db->selectRow(
                'SELECT * FROM users_webauthn WHERE credential_id = ? AND user_id = ?',
                [$id, $ceremony['user_id']]
            );
            if (!$credential) {
                throw new \RuntimeException('Public key for credential ID not found.');
            }

            if (isset($data->userHandle) && $data->userHandle !== null) {
                $userHandle = base64_decode((string) $data->userHandle, true);
                $hexUserId = dechex((int) $ceremony['user_id']);
                if (strlen($hexUserId) % 2 !== 0) {
                    $hexUserId = '0' . $hexUserId;
                }
                if ($userHandle === false || !hash_equals(hex2bin($hexUserId), $userHandle)) {
                    throw new \RuntimeException('WebAuthn user handle does not match.');
                }
            }

            // process the get request. throws WebAuthnException if it fails
            $this->webAuthn->processGet(
                $clientDataJSON,
                $authenticatorData,
                $signature,
                $credential['public_key'],
                $ceremony['challenge'],
                (int) $credential['sign_count'],
                true
            );

            $return = array();
            $return['success'] = true;
            $return['msg'] = "Authentication successful.";
            $return['redirect'] = '/dashboard';

            if($return['success']===true) {
                // Send success response
                $user = $db->selectRow(
                    'SELECT * FROM users WHERE id = ? AND status = 0 AND verified = 1 AND panel_access = 1 AND auth_method = ?',
                    [$ceremony['user_id'], 'webauthn']
                );
                if (!$user) {
                    throw new \RuntimeException('WebAuthn is unavailable for this account.');
                }

                $currentDateTime = new \DateTime();
                $currentDate = $currentDateTime->format('Y-m-d H:i:s.v');
                $credentialUpdate = ['last_used_at' => $currentDate];
                $signatureCounter = $this->webAuthn->getSignatureCounter();
                if ($signatureCounter !== null) {
                    $credentialUpdate['sign_count'] = $signatureCounter;
                }

                $db->beginTransaction();
                try {
                    $db->update('users_webauthn', $credentialUpdate, ['id' => $credential['id']]);
                    $db->update('users', ['last_login' => time()], ['id' => $user['id']]);
                    $db->insert(
                        'users_audit',
                        [
                            'user_id' => $user['id'],
                            'user_event' => 'user.login.webauthn',
                            'user_resource' => 'control.panel',
                            'user_agent' => mb_strcut($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255),
                            'user_ip' => get_client_ip(),
                            'user_location' => get_client_location(),
                            'event_time' => $currentDate,
                            'user_data' => null
                        ]
                    );
                    $db->commit();
                } catch (\Throwable $e) {
                    $db->rollBack();
                    throw $e;
                }

                Session::regenerate(true);
                $_SESSION['auth_logged_in'] = true;
                $_SESSION['auth_user_id'] = $user['id'];
                $_SESSION['auth_email'] = $user['email'];
                $_SESSION['auth_username'] = $user['username'];
                $_SESSION['auth_status'] = $user['status'];
                $_SESSION['auth_roles'] = $user['roles_mask'];
                $_SESSION['auth_force_logout'] = $user['force_logout'];
                $_SESSION['auth_remembered'] = 0;
                $_SESSION['auth_last_resync'] = \time();

                $response->getBody()->write(json_encode($return));
                return $response->withHeader('Content-Type', 'application/json');
            } else {
                $response->getBody()->write(json_encode($return));
                return $response->withHeader('Content-Type', 'application/json');
            }
        } catch (\Throwable $e) {
            error_log('WebAuthn authentication failed: ' . $e->getMessage());

            $response->getBody()->write(json_encode([
                'success' => false,
                'msg' => 'Authentication failed.'
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }
    }
}