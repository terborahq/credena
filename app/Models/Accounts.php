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

namespace App\Models;

use App\Lib\Input;
use App\Lib\ReportMetadata;
use InvalidArgumentException;
use PDO;
use PDOException;

final class Accounts extends Store
{
    public const ADMIN = 0;
    public const ANALYST = 4;

    public function account(int $id): ?array
    {
        return $this->row('SELECT u.id, email, username, status, verified, roles_mask, panel_access, auth_method, tfa_secret,
            force_logout, registered, last_login, p.registrar_iana_id, p.signature_name, p.signature_role, p.signature_contact
            FROM users u LEFT JOIN user_report_profiles p ON p.user_id = u.id WHERE u.id = ?', [$id]);
    }

    public function all(): array
    {
        return $this->rows('SELECT u.id, email, username, status, panel_access, verified, roles_mask, last_login,
            p.registrar_iana_id, p.signature_name, p.signature_role, p.signature_contact
            FROM users u LEFT JOIN user_report_profiles p ON p.user_id = u.id ORDER BY panel_access, username, u.id');
    }

    public function activeAnalysts(): array
    {
        return $this->rows('SELECT id, username FROM users WHERE panel_access = 1 AND status = 0
            AND verified = 1 ORDER BY username, id');
    }

    public static function active(array $account): bool
    {
        return (int) $account['panel_access'] === 1 && (int) $account['verified'] === 1 && (int) $account['status'] === 0;
    }

    public static function username(mixed $value): string
    {
        $name = Input::text($value, 'Username', 50);
        if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{2,49}$/D', $name)) {
            throw new InvalidArgumentException('Use 3–50 letters, numbers, dots, underscores or hyphens for the username.');
        }
        return $name;
    }

    public function create(mixed $email, mixed $name, mixed $password, int $role, int $verified, int $status, int $access,
        array $reportProfile = []): int
    {
        $email = Input::email($email);
        $name = self::username($name);
        $hash = $this->hash($password);
        try {
            $user = [
                'email' => $email, 'username' => $name, 'password' => $hash, 'roles_mask' => $role,
                'verified' => $verified, 'status' => $status, 'panel_access' => $access, 'registered' => time(),
            ];
            return $this->transaction(function () use ($user, $reportProfile) {
                $id = $this->insert('users', $user);
                $this->saveReportProfile($id, $reportProfile);
                return $id;
            });
        } catch (PDOException $error) {
            if (str_starts_with($error->getCode(), '23')) {
                throw new InvalidArgumentException('This email address is already registered.');
            }
            throw $error;
        }
    }

    public function update(int $id, int $actor, array $changes, ?string $password, bool $clearMfa, array $reportProfile = []): void
    {
        ['email' => $email, 'username' => $name, 'role' => $role, 'verified' => $verified,
            'status' => $status, 'access' => $access] = $changes;
        if ($actor === $id && ($role !== self::ADMIN || !$verified || $status !== 0 || !$access || $clearMfa || $password !== null)) {
            throw new InvalidArgumentException('Keep your own administrator access and use Profile for account security changes.');
        }
        $hash = $password === null ? null : $this->hash($password);
        try {
            $this->transaction(function () use ($id, $actor, $email, $name, $role, $verified, $status, $access, $hash, $clearMfa, $reportProfile) {
                // Lock active administrator records before checking management authority.
                $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
                if ($driver === 'sqlite') {
                    $this->query('UPDATE users SET panel_access = panel_access WHERE id = ?', [$actor]);
                }
                $admins = $this->rows('SELECT id FROM users WHERE roles_mask = 0 AND panel_access = 1 AND verified = 1
                    AND status = 0 ORDER BY id' . ($driver === 'sqlite' ? '' : ' FOR UPDATE'));
                if (!in_array($actor, array_map('intval', array_column($admins, 'id')), true)) {
                    throw new InvalidArgumentException('Administrator access changed. Sign in again.');
                }
                $current = $this->account($id);
                if (!$current) {
                    throw new InvalidArgumentException('User not found.');
                }
                $emailChanged = $current['email'] !== $email;
                if ($actor === $id && $emailChanged) {
                    throw new InvalidArgumentException('Ask another administrator to update your email address.');
                }
                $revoke = $emailChanged || $hash || $clearMfa || (int) $current['panel_access'] !== $access
                    || (int) $current['status'] !== $status || (int) $current['verified'] !== $verified
                    || (int) $current['roles_mask'] !== $role;
                $this->query('UPDATE users SET email = ?, username = ?, roles_mask = ?, verified = ?, status = ?, panel_access = ?,
                    force_logout = force_logout + ? WHERE id = ?', [$email, $name, $role, $verified, $status, $access, (int) $revoke, $id]);
                $this->saveReportProfile($id, $reportProfile);
                if ($hash) {
                    $this->query('UPDATE users SET password = ? WHERE id = ?', [$hash, $id]);
                }
                if ($emailChanged || $hash) {
                    $this->query('DELETE FROM users_resets WHERE user_id = ?', [$id]);
                }
                if ($emailChanged) {
                    $this->query('DELETE FROM users_confirmations WHERE user_id = ?', [$id]);
                }
                if ($clearMfa) {
                    $this->query("UPDATE users SET tfa_enabled = 0, tfa_secret = NULL, tfa_last_step = 0, auth_method = 'password' WHERE id = ?", [$id]);
                    $this->query('DELETE FROM users_webauthn WHERE user_id = ?', [$id]);
                }
                if ($revoke) {
                    $this->query('DELETE FROM users_remembered WHERE user_id = ?', [$id]);
                }
                $this->audit($actor, 'user.manage', 'user:' . $id);
            });
        } catch (PDOException $error) {
            if (str_starts_with($error->getCode(), '23')) {
                throw new InvalidArgumentException('This email address is already registered.');
            }
            throw $error;
        }
    }

    public function rename(int $id, string $name, array $signature = []): void
    {
        $this->transaction(function () use ($id, $name, $signature) {
            $this->query('UPDATE users SET username = ? WHERE id = ?', [$name, $id]);
            unset($signature['registrar_iana_id']);
            $this->saveReportProfile($id, $signature);
        });
    }

    private function saveReportProfile(int $id, array $profile): void
    {
        $fields = array_intersect_key($profile, ReportMetadata::LABELS);
        unset($fields['period_note']);
        if (!$fields) {
            return;
        }
        $columns = implode(', ', array_keys($fields));
        $params = implode(', ', array_fill(0, count($fields) + 1, '?'));
        $mysql = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $conflict = $mysql ? 'ON DUPLICATE KEY UPDATE ' : 'ON CONFLICT (user_id) DO UPDATE SET ';
        $updates = array_map(static fn(string $field) => $mysql ? "$field = VALUES($field)" : "$field = excluded.$field",
            array_keys($fields));
        $this->query("INSERT INTO user_report_profiles (user_id, $columns) VALUES ($params) $conflict" . implode(', ', $updates),
            [$id, ...array_values($fields)]);
    }

    public function useTotpStep(int $id, string $secret, int $step): bool
    {
        return $this->query("UPDATE users SET tfa_last_step = ? WHERE id = ? AND auth_method = '2fa'
            AND tfa_secret = ? AND tfa_last_step < ?", [$step, $id, $secret, $step])->rowCount() === 1;
    }

    public function audit(int $id, string $event, string $resource = 'control.panel'): void
    {
        $this->query('INSERT INTO users_audit (user_id,user_event,user_resource,user_agent,user_ip,event_time)
            VALUES (?,?,?,?,?,?)', [
                $id, $event, $resource,
                mb_strcut($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255), get_client_ip(), gmdate('Y-m-d H:i:s'),
            ]);
    }

    private function hash(mixed $password): string
    {
        if (!is_string($password) || !checkPasswordComplexity($password)) {
            throw new InvalidArgumentException('Use a strong password of 12–255 characters.');
        }
        return password_hash($password, PASSWORD_ARGON2ID, ['memory_cost' => 131072, 'time_cost' => 6, 'threads' => 4]);
    }
}
