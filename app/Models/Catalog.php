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

final class Catalog
{
    public const CATEGORIES = [
        'phishing' => 'Phishing',
        'malware' => 'Malware',
        'botnet' => 'Botnet',
        'pharming' => 'Pharming',
        'spam_vector' => 'Spam as a delivery vector',
        'other' => 'Other security threat',
    ];
    public const PRIORITIES = ['low' => 'Low', 'normal' => 'Normal', 'high' => 'High', 'critical' => 'Critical'];
    public const STATUSES = ['open' => 'Open', 'pending' => 'Pending', 'closed' => 'Closed'];
    public const DISPOSITIONS = ['suspected' => 'Suspected', 'confirmed' => 'Confirmed', 'mitigated' => 'Mitigated', 'false_positive' => 'False positive'];
    public const SOURCES = ['manual' => 'Manual report', 'monitoring' => 'Monitoring', 'public' => 'Public abuse report'];
    public const REGISTRATION_SOURCES = ['rdap' => 'RDAP', 'whois' => 'WHOIS', 'other' => 'Other'];
    public const ACTIONS = [
        'review_evidence' => 'Actionable evidence review',
        'refer_registrar' => 'Sponsoring registrar referral',
        'referral_followup' => 'Registrar referral follow-up',
        'registry_action' => 'Direct registry action',
        'investigate' => 'Reviewed evidence',
        'contact_registrar' => 'Contacted registrar',
        'contact_registrant' => 'Contacted registrant',
        'contact_host' => 'Contacted hosting provider',
        'request_evidence' => 'Requested more evidence',
        'refer_report' => 'Referred report',
        'suspend_domain' => 'Suspended domain',
        'restore_domain' => 'Restored domain',
        'alter_delegation' => 'Changed delegation',
        'verify_mitigation' => 'Verified mitigation',
        'no_action' => 'Decided no action was needed',
        'other' => 'Other action',
    ];
    public const OUTCOMES = ['completed' => 'Completed', 'pending' => 'Awaiting response', 'failed' => 'Unsuccessful'];
    public const EVENTS = [
        'discovered' => 'Threat reported', 'case_updated' => 'Case updated', 'domain_added' => 'Domain added',
        'domain_status' => 'Domain assessment updated', 'snapshot' => 'Evidence captured',
        'detection' => 'Source sighting recorded', 'detection_updated' => 'Source sighting updated', 'action' => 'Action recorded',
        'note' => 'Internal note added', 'shared_reply' => 'Reply sent', 'external_reply' => 'Third-party reply received',
        'share_created' => 'Share link created', 'share_revoked' => 'Share link revoked',
    ];
}
