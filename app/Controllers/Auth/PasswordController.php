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
use Pinga\Auth\EmailNotVerifiedException;
use Pinga\Auth\InvalidEmailException;
use Pinga\Auth\InvalidPasswordException;
use Pinga\Auth\InvalidSelectorTokenPairException;
use Pinga\Auth\ResetDisabledException;
use Pinga\Auth\TokenExpiredException;
use Pinga\Auth\TooManyRequestsException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

// Foundry's email-based reset and signed-in password change (MIT).
final class PasswordController extends Controller
{
    public function createForgotPassword(Request $request, Response $response): Response
    {
        return view($response, 'auth/password/forgot-password.twig', ['mailEnabled' => envi('MAIL_DRIVER') === 'smtp']);
    }

    public function forgotPassword(Request $request, Response $response): Response
    {
        if (envi('MAIL_DRIVER') !== 'smtp') {
            return $this->createForgotPassword($request, $response);
        }
        try {
            Auth::forgotPassword(Input::email(((array) $request->getParsedBody())['email'] ?? null));
        } catch (\InvalidArgumentException | InvalidEmailException | EmailNotVerifiedException | ResetDisabledException | TooManyRequestsException | \RuntimeException) {
            // Use a generic response regardless of account or delivery status.
        }
        flash('success', 'If your account can be reset, you’ll receive an email with a reset link.');
        return $response->withHeader('Location', route('forgot.password'))->withStatus(303);
    }

    public function resetPassword(Request $request, Response $response): Response
    {
        $data = $request->getMethod() === 'POST' ? (array) $request->getParsedBody() : $request->getQueryParams();
        $selector = is_string($data['selector'] ?? null) ? $data['selector'] : '';
        $token = is_string($data['token'] ?? null) ? $data['token'] : '';
        try {
            if ($request->getMethod() === 'GET') {
                auth()->canResetPasswordOrThrow($selector, $token);
                return view($response, 'auth/password/update-password.twig', compact('selector', 'token'));
            }
            $password = $data['password'] ?? null;
            if (!is_string($password) || $password !== ($data['password2'] ?? null) || !checkPasswordComplexity($password)) {
                return view($response->withStatus(422), 'auth/password/update-password.twig', [
                    'selector' => $selector, 'token' => $token, 'formError' => 'Enter matching strong passwords of 12–255 characters.',
                ]);
            }
            $this->applyReset($selector, $token, $password);
            flash('success', 'Your password has been reset.');
            return $response->withHeader('Location', route('login'))->withStatus(303);
        } catch (InvalidSelectorTokenPairException | TokenExpiredException | ResetDisabledException | InvalidPasswordException | TooManyRequestsException) {
            flash('error', 'This reset link is invalid or expired. Request a new link.');
            return $response->withHeader('Location', route('forgot.password'))->withStatus(303);
        }
    }

    public function changePassword(Request $request, Response $response): Response
    {
        $data = (array) $request->getParsedBody();
        $current = $data['old_password'] ?? null;
        $password = $data['new_password'] ?? null;
        try {
            if (!is_string($current) || !is_string($password) || !checkPasswordComplexity($password)) {
                throw new \InvalidArgumentException('Enter your current password and a strong new password of 12–255 characters.');
            }
            auth()->changePassword($current, $password);
            $userId = (int) auth()->getUserId();
            auth()->logOutEverywhereElse();
            pdo()->prepare('DELETE FROM users_resets WHERE user_id = ?')->execute([$userId]);
            (new Accounts(pdo()))->audit($userId, 'user.update.password');
            flash('success', 'Password changed. Other sessions were signed out.');
        } catch (\InvalidArgumentException $error) {
            flash('error', $error->getMessage());
        } catch (InvalidPasswordException | TooManyRequestsException) {
            flash('error', 'Password change was declined. Check your current password or try again later.');
        }
        return $response->withHeader('Location', route('profile'))->withStatus(303);
    }

    private function applyReset(string $selector, string $token, string $password): void
    {
        $pdo = pdo();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('UPDATE users_resets SET expires = expires WHERE selector = ?')->execute([$selector]);
            try {
                $result = auth()->resetPassword($selector, $token, $password);
            } catch (InvalidSelectorTokenPairException | TokenExpiredException | ResetDisabledException | InvalidPasswordException | TooManyRequestsException $error) {
                $pdo->commit(); // Retain throttling for rejected requests.
                throw $error;
            }
            $pdo->prepare('DELETE FROM users_resets WHERE user_id = ?')->execute([$result['id']]);
            $pdo->commit();
        } catch (\Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }
}
