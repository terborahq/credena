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

use App\Models\Catalog;
use InvalidArgumentException;

final class CaseAction
{
    public const EVIDENCE = ['actionable' => 'Actionable', 'insufficient' => 'Insufficient', 'disproven' => 'Abuse ruled out'];
    public const DECISIONS = [
        'refer_registrar' => 'Refer to the sponsoring registrar', 'registry_action' => 'Take direct registry action',
        'request_evidence' => 'Request more evidence', 'no_action' => 'Take no action',
    ];
    public const DELIVERY = ['sent' => 'Sent', 'acknowledged' => 'Acknowledged', 'failed' => 'Delivery failed'];
    public const VERIFICATION = [
        'mitigated' => 'Mitigation verified', 'active' => 'Abuse still active', 'inconclusive' => 'Unable to verify', 'no_response' => 'No reply received',
    ];
    public const DETAIL_LABELS = [
        'review_evidence' => 'Decision rationale', 'refer_registrar' => 'Delivery record',
        'referral_followup' => 'Verification evidence', 'registry_action' => 'Action taken and rationale', 'no_action' => 'Reason for taking no action',
    ];
    public const EXTRA_FIELDS = [
        'evidence_status', 'actionable_at', 'decision', 'collateral', 'evidence', 'registrar', 'delivery_status',
        'follow_up_at', 'related_event_id', 'verification',
    ];

    public static function fromInput(array $input): array
    {
        $type = Input::choice($input['action_type'] ?? null, Catalog::ACTIONS, 'action');
        $time = Input::dateTime($input['occurred_at'] ?? null, 'Action time', time());
        $action = [
            'action_type' => $type, 'occurred_at' => $time,
            'domain_id' => $type === 'referral_followup' ? null : Input::id($input['domain_id'] ?? null, 'domain', $type !== 'refer_registrar'),
            'detail' => Input::text($input['detail'] ?? null, self::DETAIL_LABELS[$type] ?? 'Details', 5000),
        ];
        if (in_array($type, ['review_evidence', 'refer_registrar', 'referral_followup', 'registry_action'], true) && $time > time()) {
            throw new InvalidArgumentException('Action time cannot be in the future.');
        }

        return $action + match ($type) {
            'review_evidence' => self::review($input, $time),
            'refer_registrar' => self::referral($input, $time),
            'referral_followup' => self::followUp($input, $time),
            default => ['outcome' => Input::choice($input['outcome'] ?? null, Catalog::OUTCOMES, 'outcome')],
        };
    }

    private static function review(array $input, int $time): array
    {
        $status = Input::choice($input['evidence_status'] ?? null, self::EVIDENCE, 'evidence assessment');
        $actionableAt = $status === 'actionable' ? Input::dateTime($input['actionable_at'] ?? null, 'Actionable evidence time', $time) : null;
        if ($actionableAt !== null && $actionableAt > $time) {
            throw new InvalidArgumentException('Actionable evidence time cannot be later than the review.');
        }
        return [
            'outcome' => 'completed', 'evidence_status' => $status, 'actionable_at' => $actionableAt,
            'decision' => Input::choice($input['decision'] ?? null, self::DECISIONS, 'decision'),
            'collateral' => Input::text($input['collateral'] ?? null, 'Collateral-damage assessment', 2000),
            'evidence' => Input::text($input['evidence'] ?? null, 'Evidence reviewed', 5000),
        ];
    }

    private static function referral(array $input, int $time): array
    {
        $delivery = Input::choice($input['delivery_status'] ?? null, self::DELIVERY, 'delivery status');
        return [
            'outcome' => $delivery === 'failed' ? 'failed' : 'pending', 'delivery_status' => $delivery,
            'registrar' => Input::text($input['registrar'] ?? null, 'Sponsoring registrar', 190),
            'evidence' => Input::text($input['evidence'] ?? null, 'Evidence shared', 5000),
            'follow_up_at' => self::followUpDate($input, $time, true),
        ];
    }

    private static function followUp(array $input, int $time): array
    {
        $result = Input::choice($input['verification'] ?? null, self::VERIFICATION, 'verification result');
        return [
            'outcome' => $result === 'mitigated' ? 'completed' : 'pending', 'verification' => $result,
            'related_event_id' => Input::id($input['related_event_id'] ?? null, 'registrar referral'),
            'follow_up_at' => self::followUpDate($input, $time, false),
        ];
    }

    private static function followUpDate(array $input, int $time, bool $required): ?int
    {
        $due = Input::dateTime($input['follow_up_at'] ?? null, 'Follow-up time');
        if ($required && $due === null) {
            throw new InvalidArgumentException('Choose a follow-up time.');
        }
        if ($due !== null && $due < $time) {
            throw new InvalidArgumentException('Follow-up time cannot precede the recorded action.');
        }
        return $due;
    }

    public static function auditDetails(array $action): array
    {
        $details = [
            'Evidence assessment' => self::EVIDENCE[$action['evidence_status'] ?? ''] ?? null,
            'Actionable evidence since (UTC)' => self::utc($action['actionable_at'] ?? null),
            'Decision' => self::DECISIONS[$action['decision'] ?? ''] ?? null,
            'Collateral-damage assessment' => $action['collateral'] ?? null,
            ($action['action_type'] === 'refer_registrar' ? 'Evidence shared' : 'Evidence reviewed') => $action['evidence'] ?? null,
            'Sponsoring registrar' => $action['registrar'] ?? null,
            'Delivery status' => self::DELIVERY[$action['delivery_status'] ?? ''] ?? null,
            'Referral record' => isset($action['related_event_id']) ? '#' . $action['related_event_id'] : null,
            'Verification result' => self::VERIFICATION[$action['verification'] ?? ''] ?? null,
            'Follow-up due (UTC)' => self::utc($action['follow_up_at'] ?? null),
        ];
        return array_filter($details, static fn($value) => $value !== null);
    }

    private static function utc(int|string|null $timestamp): ?string
    {
        return $timestamp === null ? null : gmdate('Y-m-d H:i:s', (int) $timestamp);
    }
}
