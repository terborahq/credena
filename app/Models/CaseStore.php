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

use App\Lib\CaseAction;
use App\Lib\DomainEvidence;
use App\Monitoring\Sighting;
use InvalidArgumentException;
use PDO;
use PDOException;

final class CaseStore extends Store
{
    private const PUBLIC_INTAKE_PREFIX = 'public:';
    public const SOURCE_SQL = "CASE WHEN EXISTS (SELECT 1 FROM public_abuse_reports p WHERE p.case_id = c.id) THEN 'public' ELSE c.source END";

    private const SELECT_CASE = 'SELECT c.*, owner.username AS assignee,
        (SELECT MIN(d.domain) FROM case_domains d WHERE d.case_id = c.id) AS first_domain,
        (SELECT COUNT(*) FROM case_domains d WHERE d.case_id = c.id) AS domain_count
        FROM abuse_cases c LEFT JOIN users owner ON owner.id = c.assigned_to';

    public function __construct(PDO $pdo, private ?DomainEvidence $collector = null)
    {
        parent::__construct($pdo);
    }

    public function queue(array $filters, int $userId, int $page): array
    {
        $clauses = [];
        $parameters = [];
        foreach (['status', 'category', 'priority', 'source'] as $filter) {
            if (!empty($filters[$filter])) {
                $clauses[] = $filter === 'source' ? self::SOURCE_SQL . ' = ?' : "c.$filter = ?";
                $parameters[] = $filters[$filter];
            }
        }
        if (!empty($filters['assignee'])) {
            if ($filters['assignee'] === 'unassigned') {
                $clauses[] = 'c.assigned_to IS NULL';
            } else {
                $clauses[] = 'c.assigned_to = ?';
                $parameters[] = $userId;
            }
        }
        if (!empty($filters['q'])) {
            $needle = strtolower($filters['q']);
            if (str_contains($needle, '.') && preg_match('/[^\x00-\x7F]/', $needle)) {
                $needle = idn_to_ascii($needle, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46) ?: $needle;
            }
            $match = '%' . strtr($needle, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $clauses[] = "(LOWER(c.reference) LIKE ? ESCAPE '!' OR EXISTS (
                SELECT 1 FROM case_domains d WHERE d.case_id = c.id AND d.domain LIKE ? ESCAPE '!'))";
            $parameters[] = $match;
            $parameters[] = $match;
        }
        $where = $clauses ? ' WHERE ' . implode(' AND ', $clauses) : '';
        $total = (int) $this->query('SELECT COUNT(*) FROM abuse_cases c' . $where, $parameters)->fetchColumn();
        $pages = max(1, (int) ceil($total / 25));
        $page = min($page, $pages);
        $offset = ($page - 1) * 25;
        $rows = $this->rows(self::SELECT_CASE . $where . " ORDER BY c.updated_at DESC, c.id DESC LIMIT 25 OFFSET $offset", $parameters);
        return compact('rows', 'total', 'pages', 'page');
    }

    public function dashboard(int $userId): array
    {
        $counts = $this->row("SELECT
            COUNT(CASE WHEN status <> 'closed' THEN 1 END) AS active,
            COUNT(CASE WHEN status <> 'closed' AND priority IN ('critical','high') THEN 1 END) AS urgent,
            COUNT(CASE WHEN status = 'pending' THEN 1 END) AS pending,
            COUNT(CASE WHEN status <> 'closed' AND assigned_to = ? THEN 1 END) AS assigned
            FROM abuse_cases", [$userId]);
        $recent = $this->rows(self::SELECT_CASE . ' ORDER BY c.updated_at DESC, c.id DESC LIMIT 6');
        $activity = $this->rows('SELECT e.event_type, e.action_type, e.occurred_at, c.reference, u.username, d.domain
            FROM case_events e JOIN abuse_cases c ON c.id = e.case_id
            LEFT JOIN users u ON e.actor_id = u.id LEFT JOIN case_domains d ON d.id = e.domain_id
            ORDER BY e.id DESC LIMIT 6');
        $mix = $this->rows("SELECT category, COUNT(*) AS total FROM abuse_cases WHERE status <> 'closed'
            GROUP BY category ORDER BY total DESC, category");
        return compact('counts', 'recent', 'activity', 'mix');
    }

    public function find(string $reference): ?array
    {
        return $this->row('SELECT c.*, ' . self::SOURCE_SQL . ' AS intake_source, u.username AS assignee, opener.username AS reporter FROM abuse_cases c
            LEFT JOIN users u ON c.assigned_to = u.id LEFT JOIN users opener ON c.opened_by = opener.id
            WHERE c.reference = ?', [$reference]);
    }

    public function domains(int $caseId): array
    {
        return $this->rows('SELECT * FROM case_domains WHERE case_id = ? ORDER BY domain, id', [$caseId]);
    }

    public function authorityReview(int $caseId): ?array
    {
        return $this->row("SELECT r.received_at, MIN(e.occurred_at) AS reviewed_at FROM case_authority_reviews r
            LEFT JOIN case_events e ON e.case_id = r.case_id AND e.event_type = 'action' AND e.outcome = 'completed'
                AND e.action_type IN ('review_evidence', 'investigate') AND e.occurred_at BETWEEN r.received_at AND ?
            WHERE r.case_id = ? GROUP BY r.received_at", [time(), $caseId]);
    }

    public function timeline(int $caseId, int $page = 1): array
    {
        $offset = ($page - 1) * 51;
        return $this->rows("SELECT e.*, a.*, u.username, d.domain
            FROM case_events e LEFT JOIN users u ON e.actor_id = u.id LEFT JOIN case_domains d ON d.id = e.domain_id
            LEFT JOIN case_action_details a ON a.event_id = e.id
            WHERE e.case_id = ? ORDER BY e.occurred_at DESC, e.id DESC LIMIT 52 OFFSET $offset", [$caseId]);
    }

    public function registrarReferrals(int $caseId): array
    {
        return $this->rows("SELECT e.id, d.domain, a.registrar FROM case_events e
            JOIN case_action_details a ON a.event_id = e.id JOIN case_domains d ON d.id = e.domain_id
            WHERE e.case_id = ? AND e.event_type = 'action' AND e.action_type = 'refer_registrar'
            ORDER BY e.occurred_at DESC, e.id DESC", [$caseId]);
    }

    public function evidence(int $caseId, int $domainId): ?array
    {
        $domain = $this->row('SELECT * FROM case_domains WHERE case_id = ? AND id = ?', [$caseId, $domainId]);
        if (!$domain) {
            return null;
        }
        $snapshots = $this->rows('SELECT s.*, u.username FROM domain_snapshots s LEFT JOIN users u ON u.id = s.captured_by
            WHERE s.case_domain_id = ? ORDER BY s.captured_at DESC, s.id DESC', [$domainId]);
        $detections = $this->rows('SELECT n.*, r.run_key, e.observed_url, e.detection_id AS automated_detection_id FROM domain_detections n
            LEFT JOIN monitoring_runs r ON r.id = n.run_id LEFT JOIN monitoring_evidence e ON e.detection_id = n.id
            WHERE n.case_domain_id = ? ORDER BY n.first_seen_at DESC, n.id DESC', [$domainId]);
        return compact('domain', 'snapshots', 'detections');
    }

    public function shares(int $caseId): array
    {
        return $this->rows('SELECT id, label, created_at, expires_at, revoked_at, last_reply_at
            FROM case_shares WHERE case_id = ? ORDER BY id DESC', [$caseId]);
    }

    public function messages(int $caseId, ?int $shareId, int $page = 1): array
    {
        $offset = ($page - 1) * 50;
        $scope = $shareId === null ? 'm.share_id IS NULL' : 'm.share_id = ?';
        $parameters = $shareId === null ? [$caseId] : [$caseId, $shareId];
        $result = $this->rows("SELECT m.*, u.username FROM case_messages m LEFT JOIN users u ON u.id = m.author_id
            WHERE m.case_id = ? AND $scope ORDER BY m.id DESC LIMIT 51 OFFSET $offset", $parameters);
        return ['older' => count($result) > 50, 'messages' => array_reverse(array_slice($result, 0, 50))];
    }

    /**
     * Use source=monitoring with a stable intake key for repeatable automated intake.
     * Cron workers can call the same method as the panel.
     */
    public function create(array $case, array $domains, ?int $actor, string $source = 'manual', ?string $intakeKey = null): string
    {
        $domains = array_values(array_unique(array_map(Domains::normalize(...), $domains)));
        if (!$domains) {
            throw new InvalidArgumentException('Add at least one valid domain.');
        }
        if (!in_array($source, ['manual', 'monitoring'], true) || ($source === 'monitoring' && !$intakeKey)) {
            throw new InvalidArgumentException('A monitoring case requires a stable intake key.');
        }
        try {
            $created = $this->transaction(fn() => $this->insertCase($case, $domains, $actor, $source, $intakeKey));
        } catch (PDOException $error) {
            if ($intakeKey !== null && str_starts_with($error->getCode(), '23')) {
                $existing = $this->row('SELECT reference FROM abuse_cases WHERE intake_key = ?', [$intakeKey]);
                if ($existing) {
                    return $existing['reference'];
                }
            }
            throw $error;
        }
        if ($source === 'manual') {
            $this->captureEvidence($created['id'], $domains);
        }
        return $created['reference'];
    }

    public function createPublicReport(string $operator, string $email, array $domains, string $category, string $evidence, string $proof): array
    {
        $intakeKey = self::PUBLIC_INTAKE_PREFIX . hash('sha256', $proof);
        $submission = [
            'operator_name' => $operator, 'reporter_email' => $email, 'submitted_at' => time(),
            'reported_domains' => json_encode($domains, JSON_THROW_ON_ERROR), 'reported_category' => $category, 'evidence' => $evidence,
        ];
        try {
            return $this->transaction(function () use ($category, $domains, $submission, $intakeKey) {
                $case = $this->insertCase(['category' => $category, 'priority' => 'normal', 'discovered_at' => $submission['submitted_at']],
                    $domains, null, 'public', $intakeKey);
                $this->query('INSERT INTO public_abuse_reports
                    (case_id, operator_name, reporter_email, submitted_at, reported_domains, reported_category, evidence) VALUES (?, ?, ?, ?, ?, ?, ?)',
                    [$case['id'], ...array_values($submission)]);
                return $submission + ['reference' => $case['reference'], 'created' => true];
            });
        } catch (PDOException $error) {
            if (str_starts_with($error->getCode(), '23')) {
                $existing = $this->row('SELECT c.reference, p.* FROM abuse_cases c JOIN public_abuse_reports p ON p.case_id = c.id
                    WHERE c.intake_key = ?', [$intakeKey]);
                if ($existing) {
                    return $existing + ['created' => false];
                }
            }
            throw $error;
        }
    }

    public function publicReport(int $caseId): ?array
    {
        $report = $this->row('SELECT * FROM public_abuse_reports WHERE case_id = ?', [$caseId]);
        if ($report !== null) {
            $report['reported_domains'] = json_decode($report['reported_domains'], true, flags: JSON_THROW_ON_ERROR);
        }
        return $report;
    }

    public function recordMonitoring(int $runId, int $revision, string $feedKey, string $feedName, string $reference,
        string $domain, Sighting $sighting, int $seenAt): bool
    {
        $caseKey = 'feed:' . hash('sha256', "$feedKey\0$domain\0" . $sighting->category);
        $observationKey = hash('sha256', $caseKey . "\0" . ($sighting->url ?? ''));
        $caseId = $this->transaction(function () use ($runId, $revision, $feedName, $reference, $domain, $sighting, $seenAt, $caseKey, $observationKey) {
            if (!$this->lockInventoryRevision($revision)) {
                return false;
            }

            $comment = $sighting->commentOnCase ? $sighting->note : null;
            $case = $this->row('SELECT id FROM abuse_cases WHERE intake_key = ?', [$caseKey]);
            if ($case === null) {
                $case = $this->insertCase([
                    'category' => $sighting->category, 'priority' => 'normal',
                    'note' => "Reported by $feedName." . ($comment !== null ? "\n\n$comment" : ''),
                    'discovered_at' => $seenAt,
                ], [$domain], null, 'monitoring', $caseKey);
            }
            $caseId = (int) $case['id'];
            $this->query('UPDATE abuse_cases SET updated_at = updated_at WHERE id = ?', [$caseId]);
            $existing = $this->row('SELECT d.id, d.case_domain_id, d.last_seen_at, d.cleared_at, d.note FROM monitoring_evidence e
                JOIN domain_detections d ON d.id = e.detection_id WHERE e.observation_key = ?', [$observationKey]);
            if ($existing === null) {
                $domainId = (int) $this->query('SELECT id FROM case_domains WHERE case_id = ? AND domain = ?', [$caseId, $domain])->fetchColumn();
                $detectionId = $this->insertDetection($caseId, $domainId, null, [
                    'run_id' => $runId, 'source_name' => $feedName, 'source_reference' => $reference,
                    'first_seen_at' => $seenAt, 'last_seen_at' => $seenAt, 'note' => $sighting->note,
                ], $comment !== null ? "$feedName\n$comment" : null);
                $this->query('INSERT INTO monitoring_evidence (observation_key, detection_id, observed_url) VALUES (?, ?, ?)',
                    [$observationKey, $detectionId, $sighting->url]);
                $this->recordRunObservation($runId, $detectionId, $seenAt);
                $this->touch($caseId);
                return $caseId;
            }
            if ($seenAt > $existing['last_seen_at']) {
                $renewed = $existing['cleared_at'] !== null && $existing['cleared_at'] <= $seenAt;
                $this->query('UPDATE domain_detections SET run_id = ?, last_seen_at = ?, cleared_at = ?, note = ? WHERE id = ?',
                    [$runId, $seenAt, $renewed ? null : $existing['cleared_at'], $comment ?? $existing['note'], $existing['id']]);
                if ($renewed) {
                    $this->event($caseId, 'detection_updated', "$feedName · sighting renewed", null, (int) $existing['case_domain_id'], $seenAt);
                    $this->touch($caseId);
                }
            }
            $this->recordRunObservation($runId, (int) $existing['id'], $seenAt);
            return $caseId;
        });
        if ($caseId === false) {
            return false;
        }
        $this->captureEvidence($caseId, [$domain]);
        return true;
    }

    private function recordRunObservation(int $runId, int $detectionId, int $seenAt): void
    {
        $conflict = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? ' ON DUPLICATE KEY UPDATE observed_at = monitoring_observations.observed_at'
            : ' ON CONFLICT (run_id, detection_id) DO NOTHING';
        $this->query('INSERT INTO monitoring_observations (run_id, detection_id, observed_at) VALUES (?, ?, ?)' . $conflict,
            [$runId, $detectionId, $seenAt]);
    }

    public function clearAbsentMonitoringSightings(int $revision, string $feedKey, string $runKey, string $domain, int $checkedAt): bool
    {
        // Positive observations from this check have already advanced last_seen_at.
        $absent = $this->rows('SELECT d.id, d.case_domain_id, d.source_name, cd.case_id
            FROM case_domains cd
            JOIN domain_detections d ON d.case_domain_id = cd.id
            JOIN monitoring_evidence e ON e.detection_id = d.id
            JOIN monitoring_runs r ON r.id = d.run_id
            WHERE cd.domain = ? AND r.run_key LIKE ? AND d.cleared_at IS NULL AND d.last_seen_at < ?
            ORDER BY cd.case_id, d.id', [$domain, "worker:$feedKey:%", $checkedAt]);
        if (!$absent) {
            return true;
        }

        return $this->transaction(function () use ($revision, $runKey, $checkedAt, $absent) {
            if (!$this->lockInventoryRevision($revision)) {
                return false;
            }
            foreach ($absent as $detection) {
                $caseId = (int) $detection['case_id'];
                $this->query('UPDATE abuse_cases SET updated_at = updated_at WHERE id = ?', [$caseId]);
                $updated = $this->query('UPDATE domain_detections SET cleared_at = ?
                    WHERE id = ? AND cleared_at IS NULL AND last_seen_at < ?', [$checkedAt, $detection['id'], $checkedAt]);
                if ($updated->rowCount()) {
                    $this->event($caseId, 'detection_updated', $detection['source_name'] . " · no longer listed at check ($runKey)",
                        null, (int) $detection['case_domain_id'], $checkedAt);
                    $this->touch($caseId);
                }
            }
            return true;
        });
    }

    public function updateCase(int $caseId, int $actor, array $data): void
    {
        $this->write($caseId, function (array $current) use ($caseId, $actor, $data) {
            if ($current['edit_version'] != $data['version']) {
                throw new InvalidArgumentException('This case changed while you were editing. Reload it and try again.');
            }
            $changes = [];
            foreach (['status' => Catalog::STATUSES, 'category' => Catalog::CATEGORIES, 'priority' => Catalog::PRIORITIES] as $key => $labels) {
                if ($current[$key] !== $data[$key]) {
                    $changes[] = ucfirst($key) . ' changed from ' . $labels[$current[$key]] . ' to ' . $labels[$data[$key]] . '.';
                }
            }
            if ((int) $current['assigned_to'] !== (int) $data['assigned_to']) {
                $this->validateAssignee($data['assigned_to']);
                $old = $current['assigned_to'] ? (new Accounts($this->pdo))->account((int) $current['assigned_to']) : null;
                $new = $data['assigned_to'] ? (new Accounts($this->pdo))->account($data['assigned_to']) : null;
                $changes[] = 'Assignee changed from ' . ($old['username'] ?? 'unassigned') . ' to ' . ($new['username'] ?? 'unassigned') . '.';
            }
            if ($current['note'] !== $data['note']) {
                $changes[] = 'Internal case notes updated.';
            }
            if ($current['shared_summary'] !== $data['shared_summary']) {
                $changes[] = 'Shared summary updated.';
            }
            if (array_key_exists('authority_received_at', $data)) {
                $received = $data['authority_received_at'];
                $previous = $this->row('SELECT received_at FROM case_authority_reviews WHERE case_id = ?', [$caseId]);
                if ($received !== ($previous === null ? null : (int) $previous['received_at'])) {
                    $this->query('DELETE FROM case_authority_reviews WHERE case_id = ?', [$caseId]);
                    if ($received !== null) {
                        $this->query('INSERT INTO case_authority_reviews (case_id, received_at) VALUES (?, ?)', [$caseId, $received]);
                    }
                    $changes[] = $received === null ? 'Authority review tracking disabled.'
                        : 'Authority review tracked from ' . gmdate('Y-m-d H:i:s', $received) . ' UTC.';
                }
            }
            if ($changes === []) {
                return;
            }
            $closed = $data['status'] === 'closed' ? ($current['closed_at'] ?? time()) : null;
            $this->query('UPDATE abuse_cases SET category = ?, priority = ?, status = ?, note = ?, assigned_to = ?,
                shared_summary = ?, closed_at = ? WHERE id = ?', [
                $data['category'], $data['priority'], $data['status'], $data['note'], $data['assigned_to'],
                $data['shared_summary'], $closed, $caseId,
            ]);
            $this->event($caseId, 'case_updated', implode("\n", $changes), $actor);
        });
    }

    public function addDomains(int $caseId, int $actor, array $domains): void
    {
        $this->write($caseId, function () use ($caseId, $actor, $domains) {
            $existing = array_column($this->domains($caseId), 'domain');
            $added = array_diff($domains, $existing);
            if (!$added) {
                throw new InvalidArgumentException('Those domains are already attached to this case.');
            }
            foreach ($added as $domain) {
                $id = $this->insertDomain($caseId, $domain);
                $this->event($caseId, 'domain_added', 'Added to the case.', $actor, $id);
            }
        });
    }

    public function setDisposition(int $caseId, int $domainId, int $actor, string $status): void
    {
        $this->write($caseId, function () use ($caseId, $domainId, $actor, $status) {
            $domain = $this->requireDomain($caseId, $domainId);
            if ($domain['disposition'] !== $status) {
                $this->query('UPDATE case_domains SET disposition = ? WHERE id = ?', [$status, $domainId]);
                $this->event($caseId, 'domain_status', 'Changed from ' . Catalog::DISPOSITIONS[$domain['disposition']]
                    . ' to ' . Catalog::DISPOSITIONS[$status] . '.', $actor, $domainId);
            }
        });
    }

    public function snapshot(int $caseId, int $domainId, ?int $actor, array $values): void
    {
        $this->write($caseId, function () use ($caseId, $domainId, $actor, $values) {
            $this->requireDomain($caseId, $domainId);
            $this->insertSnapshot($caseId, $domainId, $actor, $values);
        });
    }

    public function detection(int $caseId, int $domainId, ?int $actor, array $values): void
    {
        $this->write($caseId, function () use ($caseId, $domainId, $actor, $values) {
            $this->requireDomain($caseId, $domainId);
            $this->insertDetection($caseId, $domainId, $actor, $values);
        });
    }

    public function updateDetection(int $caseId, int $domainId, int $detectionId, ?int $actor, int $lastSeen, ?int $cleared): void
    {
        $this->write($caseId, function () use ($caseId, $domainId, $detectionId, $actor, $lastSeen, $cleared) {
            $this->requireDomain($caseId, $domainId);
            $existing = $this->row('SELECT * FROM domain_detections WHERE id = ? AND case_domain_id = ?', [$detectionId, $domainId]);
            if (!$existing || $lastSeen < (int) $existing['last_seen_at'] || ($cleared !== null && $cleared < $lastSeen)) {
                throw new InvalidArgumentException('Last seen cannot precede the prior sighting. Delisting cannot precede last seen.');
            }
            if ((int) $existing['last_seen_at'] === $lastSeen && (int) $existing['cleared_at'] === (int) $cleared) {
                return;
            }
            $this->query('UPDATE domain_detections SET last_seen_at = ?, cleared_at = ? WHERE id = ?',
                [$lastSeen, $cleared, $detectionId]);
            $this->event($caseId, 'detection_updated', $existing['source_name'] . ($cleared !== null ? ' · delisting recorded' : ' · sighting updated'),
                $actor, $domainId, $cleared ?? $lastSeen);
        });
    }

    public function recordAction(int $caseId, int $actor, array $action): void
    {
        $this->write($caseId, function () use ($caseId, $actor, $action) {
            $domainId = $action['domain_id'];
            if ($action['action_type'] === 'referral_followup') {
                $referral = $this->row("SELECT e.domain_id, e.occurred_at FROM case_events e JOIN case_action_details a ON a.event_id = e.id
                    WHERE e.id = ? AND e.case_id = ? AND e.event_type = 'action' AND e.action_type = 'refer_registrar'",
                    [$action['related_event_id'], $caseId]);
                if (!$referral) {
                    throw new InvalidArgumentException('Choose a registrar referral for this case.');
                }
                if ($action['occurred_at'] < (int) $referral['occurred_at']) {
                    throw new InvalidArgumentException('Verification time cannot precede the referral.');
                }
                $domainId = (int) $referral['domain_id'];
            } elseif ($action['action_type'] === 'refer_registrar' && $domainId === null) {
                throw new InvalidArgumentException('Choose the domain being referred to its sponsoring registrar.');
            }
            if ($domainId !== null) {
                $this->requireDomain($caseId, $domainId);
            }
            $eventId = $this->event($caseId, 'action', $action['detail'], $actor, $domainId, $action['occurred_at'], $action['action_type'], $action['outcome']);
            $details = array_intersect_key($action, array_flip(CaseAction::EXTRA_FIELDS));
            if ($details) {
                $columns = implode(', ', array_keys($details));
                $params = implode(', ', array_fill(0, count($details) + 1, '?'));
                $this->query("INSERT INTO case_action_details (event_id, $columns) VALUES ($params)", [$eventId, ...array_values($details)]);
            }
        });
    }

    public function addMessage(int $caseId, int $actor, string $body, ?int $shareId): void
    {
        $this->write($caseId, function () use ($caseId, $actor, $body, $shareId) {
            $share = $shareId ? $this->row('SELECT * FROM case_shares WHERE id = ? AND case_id = ?', [$shareId, $caseId]) : null;
            if ($shareId && (!$share || $share['revoked_at'] || $share['expires_at'] <= time())) {
                throw new InvalidArgumentException('Choose an active share link or post an internal note.');
            }
            $this->insert('case_messages', [
                'case_id' => $caseId, 'author_id' => $actor, 'share_id' => $shareId, 'body' => $body, 'created_at' => time(),
            ]);
            $this->event($caseId, $shareId ? 'shared_reply' : 'note', $share['label'] ?? 'Internal conversation', $actor);
        });
    }

    public function createShare(int $caseId, int $actor, string $label, int $days): string
    {
        return $this->write($caseId, function () use ($caseId, $actor, $label, $days) {
            $token = bin2hex(random_bytes(32));
            $now = time();
            $this->insert('case_shares', [
                'case_id' => $caseId, 'label' => $label, 'token_hash' => hash('sha256', $token),
                'created_by' => $actor, 'created_at' => $now, 'expires_at' => $now + $days * 86400,
            ]);
            $this->event($caseId, 'share_created', $label, $actor);
            return $token;
        });
    }

    public function revokeShare(int $caseId, int $actor, int $shareId): void
    {
        $this->write($caseId, function () use ($caseId, $actor, $shareId) {
            $share = $this->row('SELECT label FROM case_shares WHERE id = ? AND case_id = ? AND revoked_at IS NULL', [$shareId, $caseId]);
            if (!$share) {
                throw new InvalidArgumentException('This share link is already revoked or does not exist.');
            }
            $this->query('UPDATE case_shares SET revoked_at = ? WHERE id = ?', [time(), $shareId]);
            $this->event($caseId, 'share_revoked', $share['label'], $actor);
        });
    }

    public function sharedCase(string $token): ?array
    {
        return $this->row('SELECT s.id AS share_id, s.case_id, s.expires_at, c.reference, c.category, c.status, c.shared_summary
            FROM case_shares s JOIN abuse_cases c ON c.id = s.case_id
            WHERE s.token_hash = ? AND s.revoked_at IS NULL AND s.expires_at > ?', [hash('sha256', $token), time()]);
    }

    public function guestReply(int $caseId, string $token, string $name, string $body): void
    {
        $this->write($caseId, function (array $current) use ($caseId, $token, $name, $body) {
            $share = $this->sharedCase($token);
            if (!$share || (int) $share['case_id'] !== $caseId || $current['status'] === 'closed') {
                throw new InvalidArgumentException('This conversation is closed or the link has expired.');
            }
            $now = time();
            $updated = $this->query('UPDATE case_shares SET last_reply_at = ?
                WHERE id = ? AND (last_reply_at IS NULL OR last_reply_at <= ?)',
                [$now, $share['share_id'], $now - 15]);
            if (!$updated->rowCount()) {
                throw new InvalidArgumentException('Please wait 15 seconds between replies.');
            }
            $this->insert('case_messages', [
                'case_id' => $caseId, 'share_id' => $share['share_id'], 'guest_name' => $name, 'body' => $body, 'created_at' => $now,
            ]);
            $this->event($caseId, 'external_reply', 'Received a reply from ' . $name . '.', null);
        });
    }

    private function lockInventoryRevision(int $revision): bool
    {
        // Serialize feed writes against inventory replacement and source changes.
        $this->query('UPDATE monitoring_settings SET revision = revision WHERE id = 1 AND revision = ?', [$revision]);
        $active = $this->query('SELECT revision FROM monitoring_settings WHERE id = 1')->fetchColumn();
        return $active !== false && (int) $active === $revision;
    }

    private function insertCase(array $case, array $domains, ?int $actor, string $source, ?string $intakeKey): array
    {
        $now = time();
        $reference = 'CR-' . strtoupper(bin2hex(random_bytes(6)));
        $this->validateAssignee($case['assigned_to'] ?? null);
        $id = $this->insert('abuse_cases', [
            'reference' => $reference, 'category' => $case['category'], 'priority' => $case['priority'],
            'note' => $case['note'] ?? '', 'assigned_to' => $case['assigned_to'] ?? null,
            'discovered_at' => $case['discovered_at'] ?? $now, 'status' => 'open', 'source' => $source === 'public' ? 'manual' : $source,
            'intake_key' => $intakeKey, 'opened_by' => $actor, 'created_at' => $now, 'updated_at' => $now,
        ]);
        foreach ($domains as $domain) {
            $this->insertDomain($id, $domain);
        }
        $this->event($id, 'discovered', Catalog::SOURCES[$source], $actor, occurredAt: $case['discovered_at'] ?? $now);
        return compact('id', 'reference');
    }

    private function captureEvidence(int $caseId, array $domains): void
    {
        if ($this->collector === null) {
            return;
        }
        $in = implode(',', array_fill(0, count($domains), '?'));
        try {
            $rows = $this->rows("SELECT d.id, d.domain FROM case_domains d WHERE d.case_id = ? AND d.domain IN ($in)
                AND NOT EXISTS (SELECT 1 FROM domain_snapshots s WHERE s.case_domain_id = d.id)", [$caseId, ...$domains]);
            if (!$rows) {
                return;
            }
            // Lookups run after intake commits and before taking a case write lock.
            $snapshots = $this->collector->capture(array_column($rows, 'domain'));
            if (!$snapshots) {
                return;
            }
            $this->write($caseId, function () use ($caseId, $rows, $snapshots) {
                foreach ($rows as $row) {
                    if (isset($snapshots[$row['domain']])
                        && !$this->row('SELECT id FROM domain_snapshots WHERE case_domain_id = ? LIMIT 1', [$row['id']])) {
                        $this->insertSnapshot($caseId, (int) $row['id'], null, $snapshots[$row['domain']]);
                    }
                }
            });
        } catch (PDOException) {
            error_log('Credena could not save an automatic evidence snapshot for case ' . $caseId . '.');
        }
    }

    private function insertSnapshot(int $caseId, int $domainId, ?int $actor, array $values): void
    {
        $fields = array_intersect_key($values, array_flip([
            'captured_at', 'registrar', 'contact_email', 'hosting_provider', 'dns_records', 'ip_details',
            'domain_statuses', 'registration_dates', 'registration_source',
        ]));
        $this->insert('domain_snapshots', ['case_domain_id' => $domainId, 'captured_by' => $actor] + $fields);
        $this->event($caseId, 'snapshot', 'Saved DNS, registration or infrastructure evidence.', $actor, $domainId,
            $values['captured_at']);
    }

    private function insertDetection(int $caseId, int $domainId, ?int $actor, array $values, ?string $detail = null): int
    {
        $fields = array_intersect_key($values, array_flip([
            'run_id', 'source_name', 'source_reference', 'first_seen_at', 'last_seen_at', 'cleared_at', 'note',
        ]));
        $id = $this->insert('domain_detections', ['case_domain_id' => $domainId] + $fields);
        $this->event($caseId, 'detection', $detail ?? $values['source_name'], $actor, $domainId, $values['first_seen_at']);
        return $id;
    }

    private function touch(int $caseId): void
    {
        $this->query('UPDATE abuse_cases SET updated_at = ?, edit_version = edit_version + 1 WHERE id = ?', [time(), $caseId]);
    }

    private function write(int $id, callable $callback): mixed
    {
        return $this->transaction(function () use ($id, $callback) {
            // Serialize related writes so status, share validity and timeline updates agree.
            $this->query('UPDATE abuse_cases SET updated_at = updated_at WHERE id = ?', [$id]);
            $case = $this->row('SELECT * FROM abuse_cases WHERE id = ?', [$id]);
            if (!$case) {
                throw new InvalidArgumentException('Case not found.');
            }
            $result = $callback($case);
            $this->touch($id);
            return $result;
        });
    }

    private function event(int $caseId, string $type, string $detail, ?int $actor, ?int $domainId = null,
        ?int $occurredAt = null, ?string $action = null, ?string $outcome = null): int
    {
        return $this->insert('case_events', [
            'case_id' => $caseId, 'event_type' => $type, 'detail' => $detail, 'actor_id' => $actor, 'domain_id' => $domainId,
            'action_type' => $action, 'outcome' => $outcome, 'occurred_at' => $occurredAt ?? time(), 'recorded_at' => time(),
        ]);
    }

    private function insertDomain(int $caseId, string $domain): int
    {
        return $this->insert('case_domains', [
            'case_id' => $caseId, 'domain' => $domain, 'tld' => substr($domain, strrpos($domain, '.') + 1),
        ]);
    }

    private function requireDomain(int $caseId, int $domainId): array
    {
        return $this->row('SELECT * FROM case_domains WHERE case_id = ? AND id = ?', [$caseId, $domainId])
            ?? throw new InvalidArgumentException('Choose a domain attached to this case.');
    }

    private function validateAssignee(?int $id): void
    {
        if ($id) {
            $account = (new Accounts($this->pdo))->account($id);
            if (!$account || !Accounts::active($account)) {
                throw new InvalidArgumentException('Choose an approved, active user for the assignment.');
            }
        }
    }
}
