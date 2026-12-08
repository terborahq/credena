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
use DragonOfMercy\PhpPdf\Color;
use DragonOfMercy\PhpPdf\Document;
use DragonOfMercy\PhpPdf\Font;
use DragonOfMercy\PhpPdf\Page;
use Transliterator;

final class ReportPdf
{
    private const LEFT = 16;
    private const RIGHT = 194;
    private const BOTTOM = 275;

    private Document $document;
    private Page $page;
    private Font $font;
    private ?Transliterator $transliterator = null;
    private Color $ink;
    private Color $muted;
    private Color $teal;
    private Color $pale;
    private float $y;
    private ?string $caseReference = null;

    public function render(array $report, string $scope, array $filters, array $domains, ?int $until, ?array $issue = null): string
    {
        $this->document = new Document();
        $this->ink = Color::rgb(22, 44, 55);
        $this->muted = Color::rgb(72, 92, 104);
        $this->teal = Color::rgb(0, 103, 104);
        $this->pale = Color::rgb(234, 246, 244);
        $regular = '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf';
        $bold = '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf';
        if (is_readable($regular) && is_readable($bold)) {
            $this->document->registerFontFamily('Credena', $regular, $bold);
            $this->font = Font::custom('Credena');
        } else {
            $this->font = Font::helvetica();
            $this->transliterator = Transliterator::create('Any-Latin; Latin-ASCII');
        }

        $this->document->setHeader(function (Page $page): void {
            $page->setFillColor($this->teal)->rect(0, 0, 210, 3)->fill();
            $page->setFillColor($this->teal)->setFont($this->font->bold(), 10)->text(self::LEFT, 14, 'CREDENA');
            $page->setFillColor($this->muted)->setFont($this->font, 9)->text(127, 14, 'DNS ABUSE OPERATIONS');
            $page->setStrokeColor($this->pale)->line(self::LEFT, 19, self::RIGHT, 19)->stroke();
        });
        $this->document->setFooter(function (Page $page, int $number, int $total): void {
            $page->setStrokeColor($this->pale)->line(self::LEFT, 281, self::RIGHT, 281)->stroke();
            $page->setFillColor($this->muted)->setFont($this->font, 8)->text(self::LEFT, 287, 'Credena  /  Case report  /  UTC');
            $label = "Page $number of $total";
            $page->text(self::RIGHT - $page->stringWidth($label), 287, $label);
        });

        $this->newPage();
        $this->line('DNS abuse report', 28, true, $this->ink);
        $this->line('Specification 11(3)(b)  /  DNS abuse monitoring', 11, true, $this->teal);
        $this->y += 2;
        $this->line($scope, 11, true);
        $this->line(implode('  /  ', $filters), 10);
        if ($domains) {
            $this->line('Exact domain scope: ' . implode(', ', $domains), 9);
        }
        $audit = isset($report['findings']);
        if (!isset($issue['issued_at'], $issue['issuer'])) {
            $this->line('Generated ' . self::date(time()) . ' UTC', 9, false, $this->muted);
        } else {
            if (isset($issue['id'])) {
                $this->line('Archived version ' . $issue['version'] . ' / ' . $issue['id'], 10, true, $this->teal);
            }
            $this->line('Issued ' . self::date($issue['issued_at']) . ' UTC by ' . $issue['issuer'], 9, false, $this->muted);
            if (isset($issue['correction_reason'])) {
                $this->line('Supersedes ' . $issue['supersedes_id'] . ' / ' . $issue['correction_reason'], 9);
            }
        }
        $signature = array_filter([$issue['signature_name'] ?? null, $issue['signature_role'] ?? null, $issue['signature_contact'] ?? null],
            static fn($value) => $value !== null && $value !== '');
        if ($signature) {
            $this->line('Report signature / ' . implode('  /  ', $signature), 10);
        }
        if (isset($issue['registrar_iana_id'])) {
            $this->line('Registrar IANA ID ' . $issue['registrar_iana_id'], 9, false, $this->muted);
        }
        if (isset($issue['period_note'])) {
            $this->line('Period note', 10, true);
            foreach (preg_split('/\R/u', $issue['period_note']) as $line) {
                $this->line($line, 10);
            }
        }

        $this->y += 4;
        $this->space(28);
        $coverage = $report['coverage'];
        $this->metrics(!$audit ? [
            'Cases' => count($report['cases']),
            'Unique domains' => $report['domainCount'],
            'Actions recorded' => $report['actionCount'],
            'Unique checked' => $coverage['unique_checked'] ?? null,
        ] : [
            'Unique findings' => count($report['findings']),
            'Sighting records' => $report['sightingCount'],
            'Run observations' => $report['observationCount'],
            'Actions recorded' => $report['actionCount'],
        ]);
        $this->line(($audit ? 'Case status as issued / ' : 'Current status / ') . self::counts($report['statuses'], Catalog::STATUSES), 10, true);
        if ($audit) {
            $this->line('A finding counts once per domain and threat category in the period. Each positive detection in a run counts as one recorded observation.', 9);
            $this->line('The accompanying CSV includes each recorded run link and its sighting ID. Legacy records may only show first and latest dates and the latest known run.', 9);
            if ($report['findings']) {
                $this->line('Unique findings by category / ' . self::counts(array_count_values(array_column($report['findings'], 'category')), Catalog::CATEGORIES), 10);
            }
        }
        if ($report['categories']) {
            $this->line('Threats by case: ' . self::counts($report['categories'], Catalog::CATEGORIES), 10);
        }
        if ($report['actionsByType']) {
            $this->line('Actions by type: ' . self::counts($report['actionsByType'], Catalog::ACTIONS), 10);
            $this->line('Action outcomes: ' . self::counts($report['actionOutcomes'], Catalog::OUTCOMES), 10);
        }
        if ($report['months']) {
            $this->line('Discoveries by month: ' . self::counts($report['months'], []), 10);
        }
        if ($coverage === null) {
            $this->line('Coverage is available on period reports covering the entire workspace or TLD.', 9, false, $this->muted);
        } else {
            $this->coverageSection($coverage);
        }
        $this->line($audit ? 'Case status and assessments reflect issuance. Actions occurred within the period.'
            : ($until === null
            ? 'Status and assessment are current. Actions and feed sightings include the case history.'
            : 'Status and assessment are current. Actions occurred in the period. Feed sightings overlap the period and show their recorded dates.'),
            9, false, $this->muted);

        $this->y += 6;
        $this->space(32);
        $this->line('Case records', 17, true, $this->ink);
        if (!$report['cases']) {
            $this->line('No matching cases were found.', 11);
        }
        foreach ($report['cases'] as $case) {
            $this->caseRecord($case, $audit);
        }
        return $this->document->output();
    }

    private function coverageSection(array $coverage): void
    {
        $this->y += 4;
        $this->space(24);
        $this->line('Monitoring coverage', 14, true, $this->teal);
        if (!$coverage['by_tld']) {
            $this->line('No domain-level run data for this scope and date range.', 9, false, $this->muted);
        }
        if ($coverage['legacy_runs']) {
            $this->line('Aggregate-only runs in scope (' . number_format($coverage['legacy_runs'])
                . '). Across all runs, ' . number_format($coverage['reviewed']) . ' checks succeeded and '
                . number_format($coverage['failed']) . ' failed.', 9);
        }
        foreach ($coverage['by_tld'] as $suffix => $row) {
            $this->line('.' . $suffix . ' / ' . number_format($row['unique_checked']) . ' of ' . number_format($row['inventory'])
                . ' unique names checked (' . number_format($row['unreviewed']) . ' unchecked)', 10, true);
            $this->line(number_format($row['reviewed'] + $row['failed']) . ' attempts / '
                . number_format($row['failed']) . ' failed / ' . number_format($row['skipped']) . ' skipped / '
                . number_format($row['days_without_checks']) . ' elapsed UTC days without a successful check', 9);
        }
        foreach ($coverage['feeds'] as $name => $counts) {
            $this->line($name . ' / ' . number_format($counts['reviewed']) . ' successful / '
                . number_format($counts['failed']) . ' failed / ' . number_format($counts['skipped']) . ' skipped', 9);
        }
        $this->line('Attempts may repeat a name across feeds or runs. Inventory and checked names are deduplicated for the period.', 9, false, $this->muted);
        $this->y += 2;
        $this->line('Available methods by abuse category', 11, true);
        foreach ($coverage['methodology'] as $category => $method) {
            $this->line($category . ' / ' . $method, 9);
        }
        $this->y += 2;
    }

    private function caseRecord(array $case, bool $archived): void
    {
        $this->y += 3;
        $this->space(32);
        $this->caseReference = $case['reference'];

        $this->page->setFillColor($this->pale)->rect(self::LEFT, $this->y - 4, self::RIGHT - self::LEFT, 9)->fill();
        $this->line($case['reference'] . '   /   ' . Catalog::CATEGORIES[$case['category']], 12, true, $this->teal, 3);
        $this->y += 3;
        $this->line(Catalog::STATUSES[$case['status']] . '  /  ' . Catalog::PRIORITIES[$case['priority']] . ' priority  /  '
            . Catalog::SOURCES[$case['source']] . '  /  ' . ($case['assignee'] ?? 'Unassigned'), 10, true);
        $dates = 'Discovered ' . self::date($case['discovered_at']) . '  /  Updated ' . self::date($case['updated_at']);
        if ($case['closed_at'] !== null) {
            $dates .= '  /  Closed ' . self::date($case['closed_at']);
        }
        $this->line($dates, 9, false, $this->muted);

        foreach ($case['domains'] as $domain) {
            $this->domainRecord($domain);
        }

        $this->y += 2;
        $this->space(12);
        $this->line('Actions taken', 11, true);
        if (!$case['actions']) {
            $this->line('No actions recorded in this scope.', 9, false, $this->muted, 3);
        }
        foreach ($case['actions'] as $action) {
            $this->space(12);
            $name = Catalog::ACTIONS[$action['action_type']] ?? $action['action_type'];
            $outcome = Catalog::OUTCOMES[$action['outcome']] ?? $action['outcome'];
            $target = $action['domain_id'] === null ? 'Case-wide' : $case['domains'][$action['domain_id']]['domain'];
            $record = $archived || isset($action['event_id']) ? 'Action ' . $action['id'] . ' / ' : '';
            $this->line($record . self::date($action['occurred_at']) . "  /  $name  /  $outcome", 10, true, null, 3);
            $actor = isset($action['username']) ? '  /  ' . $action['username'] : '';
            $label = CaseAction::DETAIL_LABELS[$action['action_type']] ?? '';
            $detail = $label === '' ? $action['detail'] : $label . ' / ' . $action['detail'];
            $this->line($target . $actor . ($detail === '' ? '' : '  /  ' . $detail), 9, false, null, 3);
            foreach (CaseAction::auditDetails($action) as $field => $value) {
                $this->line($field . ' / ' . $value, 9, false, null, 3);
            }
        }
        $this->caseReference = null;
    }

    private function domainRecord(array $domain): void
    {
        $this->y += 2;
        $this->space(13);
        $this->line($domain['domain'], 11, true, $this->teal);
        $this->line('Assessment: ' . Catalog::DISPOSITIONS[$domain['disposition']], 9, true, null, 3);
        if (!$domain['sightings']) {
            $this->line('No feed sightings recorded in this scope.', 9, false, $this->muted, 3);
        }
        foreach ($domain['sightings'] as $sighting) {
            $this->space(11);
            $source = $sighting['source_name'];
            if ($sighting['source_reference']) {
                $source .= '  /  ' . $sighting['source_reference'];
            }
            $this->line('Feed: ' . $source, 9, true, null, 3);
            $dates = 'First seen ' . self::date($sighting['first_seen_at']) . '  /  Last seen ' . self::date($sighting['last_seen_at']);
            if ($sighting['cleared_at'] !== null) {
                $dates .= '  /  Cleared ' . self::date($sighting['cleared_at']);
            }
            $this->line($dates, 9, false, $this->muted, 3);
            if ($sighting['observed_url']) {
                $this->line('Observed URL: ' . $sighting['observed_url'], 9, false, null, 3);
            }
            if (!empty($sighting['observations'])) {
                $observations = $sighting['observations'];
                $keys = array_unique([$observations[0]['run_key'], $observations[array_key_last($observations)]['run_key']]);
                $this->line('Sighting ' . $sighting['id'] . ' / ' . count($observations) . ' recorded run observations / '
                    . implode(' / ', $keys), 9, false, null, 3);
            } elseif (!empty($sighting['legacy_run_key'])) {
                $this->line('Sighting ' . $sighting['id'] . ' / Latest known run ' . $sighting['legacy_run_key'], 9, false, null, 3);
            }
        }
        if ($domain['snapshot']) {
            $this->snapshot($domain['snapshot']);
        }
    }

    private function snapshot(array $snapshot): void
    {
        $this->space(11);
        $source = Catalog::REGISTRATION_SOURCES[$snapshot['registration_source']] ?? '';
        $this->line('Evidence snapshot  /  ' . self::date($snapshot['captured_at']) . ($source ? "  /  $source" : ''), 9, true, null, 3);
        foreach (['registrar' => 'Registrar', 'hosting_provider' => 'Hosting provider'] as $key => $label) {
            if ($snapshot[$key]) {
                $this->line($label . ': ' . $snapshot[$key], 9, false, null, 3);
            }
        }
        foreach (['ip_details' => 'IP and network', 'domain_statuses' => 'Registration status', 'registration_dates' => 'Registration dates'] as $key => $label) {
            $values = json_decode($snapshot[$key] ?? '', true);
            foreach ((array) $values as $value) {
                if (is_array($value)) {
                    $parts = [];
                    foreach ($value as $name => $item) {
                        if (is_scalar($item)) {
                            $parts[] = is_int($name) ? (string) $item : "$name $item";
                        }
                    }
                    $value = implode(', ', $parts);
                }
                if (is_scalar($value) && (string) $value !== '') {
                    $this->line($label . ': ' . $value, 9, false, null, 3);
                }
            }
        }
    }

    private function metrics(array $items): void
    {
        $x = self::LEFT;
        foreach ($items as $label => $value) {
            $this->page->setFillColor($this->pale)->rect($x, $this->y - 5, 41.5, 21)->fill();
            $this->page->setFillColor($this->muted)->setFont($this->font, 9)->text($x + 3, $this->y + 1, $label);
            $this->page->setFillColor($this->teal)->setFont($this->font->bold(), 18)
                ->text($x + 3, $this->y + 11, $value === null ? '-' : number_format($value));
            $x += 45.5;
        }
        $this->y += 23;
    }

    private function line(string $text, float $size, bool $bold = false, ?Color $color = null, float $indent = 0): void
    {
        if ($this->transliterator) {
            $text = $this->transliterator->transliterate($text);
        }
        $font = $bold ? $this->font->bold() : $this->font;
        $width = self::RIGHT - self::LEFT - $indent;
        $step = $size * 0.47 + 0.7;

        // Preserve words in prose and split tokens such as long domain names when needed.
        $words = preg_split('/[\p{Z}\p{Cc}\p{Cf}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $lines = [];
        $line = '';
        foreach ($words as $word) {
            $next = $line === '' ? $word : "$line $word";
            if ($this->page->stringWidth($next, $font, $size) <= $width) {
                $line = $next;
                continue;
            }
            if ($line !== '') {
                $lines[] = $line;
            }
            $line = '';
            foreach (mb_str_split($word) as $character) {
                if ($this->page->stringWidth($line . $character, $font, $size) > $width) {
                    $lines[] = $line;
                    $line = '';
                }
                $line .= $character;
            }
        }
        if ($line !== '') {
            $lines[] = $line;
        }
        foreach ($lines as $line) {
            $this->space($step);
            $this->page->setFillColor($color ?? $this->ink)->setFont($font, $size)->text(self::LEFT + $indent, $this->y, $line);
            $this->y += $step;
        }
    }

    private function newPage(): void
    {
        $this->page = $this->document->addPage();
        $this->y = 31;
        if ($this->caseReference !== null) {
            $this->line($this->caseReference . '  /  Continued', 10, true, $this->teal);
            $this->y += 3;
        }
    }

    private function space(float $height): void
    {
        if ($this->y + $height > self::BOTTOM) {
            $this->newPage();
        }
    }

    private static function counts(array $counts, array $labels): string
    {
        $items = [];
        foreach ($counts as $label => $count) {
            $items[] = ($labels[$label] ?? $label) . ' ' . number_format($count);
        }
        return implode('  /  ', $items);
    }

    private static function date(int $timestamp): string
    {
        return gmdate('Y-m-d H:i', $timestamp);
    }
}
