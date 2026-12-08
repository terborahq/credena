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

use App\Models\Domains;
use Generator;
use InvalidArgumentException;

final class DomainCsv
{
    public const MAX_MIB = 512;
    public const MAX_BYTES = self::MAX_MIB * 1024 * 1024;
    private const MAX_LINE_BYTES = 16384;
    private const HEADERS = [
        'domain' => 'domain', 'domain_name' => 'domain', 'domainname' => 'domain', 'domains' => 'domain', 'fqdn' => 'domain',
        'tld' => 'tld',
        'registrar_iana_id' => 'registrar_iana_id', 'sponsoring_registrar_iana_id' => 'registrar_iana_id', 'iana_id' => 'registrar_iana_id',
        'status' => 'status', 'domain_status' => 'status', 'lifecycle_status' => 'status',
    ];

    /**
     * @param resource $file
     * @return Generator<array{domain: string, tld: ?string, registrar_iana_id: ?int, status: ?string}>
     */
    public static function read($file): Generator
    {
        $bytes = $lineNumber = $columns = 0;
        $indexes = ['domain' => 0];
        $separator = ',';
        $found = false;
        while (($line = fgets($file, self::MAX_LINE_BYTES + 2)) !== false) {
            $lineNumber++;
            $bytes += strlen($line);
            if ($bytes > self::MAX_BYTES) {
                throw new InvalidArgumentException('The CSV must be at most ' . self::MAX_MIB . ' MiB.');
            }
            if (strlen($line) > self::MAX_LINE_BYTES || !mb_check_encoding($line, 'UTF-8') || str_contains($line, "\0")) {
                throw new InvalidArgumentException("CSV row $lineNumber is too long or is not valid UTF-8.");
            }
            if ($lineNumber === 1 && str_starts_with($line, "\xEF\xBB\xBF")) {
                $line = substr($line, 3);
            }
            if (trim($line) === '') {
                continue;
            }
            $line = rtrim($line, "\r\n");
            if ($columns === 0) {
                $header = self::findHeader($line, $lineNumber);
                if ($header !== null) {
                    [$separator, $indexes, $columns] = $header;
                    self::validateRow($line, $separator, $lineNumber);
                    continue;
                }
                $columns = 1;
            }
            self::validateRow($line, $separator, $lineNumber);
            $fields = str_getcsv($line, $separator, escape: '');
            if (count($fields) !== $columns) {
                throw new InvalidArgumentException("CSV row $lineNumber has the wrong number of columns. Use a domain header for files with multiple columns.");
            }
            try {
                $domain = Domains::normalize($fields[$indexes['domain']] ?? '');
            } catch (InvalidArgumentException) {
                throw new InvalidArgumentException("CSV row $lineNumber must contain a valid domain name without a URL.");
            }
            $found = true;
            yield ['domain' => $domain] + self::details($fields, $indexes, $domain, $lineNumber);
        }
        if (!feof($file)) {
            throw new InvalidArgumentException('The CSV could not be read. Try uploading it again.');
        }
        if (!$found) {
            throw new InvalidArgumentException('The CSV must contain at least one domain.');
        }
    }

    private static function validateRow(string $line, string $separator, int $lineNumber): void
    {
        $separator = preg_quote($separator, '~');
        $field = '(?: *"(?:[^"]++|"")*+" *|[^"' . $separator . ']*+)';
        if (preg_match('~\A' . $field . '(?:' . $separator . $field . ')*\z~', $line) !== 1) {
            throw new InvalidArgumentException("CSV row $lineNumber has invalid quoting. Keep each record on a single line.");
        }
    }

    private static function findHeader(string $line, int $lineNumber): ?array
    {
        foreach ([',', ';', "\t"] as $separator) {
            $fields = str_getcsv($line, $separator, escape: '');
            $indexes = $duplicates = [];
            foreach ($fields as $index => $name) {
                $label = strtolower(preg_replace('/[ -]+/', '_', trim($name ?? '')));
                if (isset(self::HEADERS[$label])) {
                    $column = self::HEADERS[$label];
                    if (isset($indexes[$column])) {
                        $duplicates[] = $column;
                    }
                    $indexes[$column] = $index;
                }
            }
            if (isset($indexes['domain'])) {
                if ($duplicates) {
                    throw new InvalidArgumentException("CSV row $lineNumber contains duplicate inventory columns.");
                }
                return [$separator, $indexes, count($fields)];
            }
        }
        return null;
    }

    private static function details(array $fields, array $indexes, string $domain, int $lineNumber): array
    {
        $value = static fn(string $key): string => trim($fields[$indexes[$key] ?? -1] ?? '');
        try {
            $tld = Domains::tld($value('tld')) ?: null;
            if ($tld !== null && $tld !== substr($domain, strrpos($domain, '.') + 1)) {
                throw new InvalidArgumentException('The TLD must match the domain name.');
            }
            $iana = $value('registrar_iana_id');
            if ($iana !== '' && (preg_match('/^[0-9]{1,10}$/D', $iana) !== 1 || (int) $iana < 1)) {
                throw new InvalidArgumentException('Enter a positive sponsoring registrar IANA ID.');
            }
            $status = Input::text($value('status'), 'Status', 255, false);
            if ($status !== null && preg_match('/\p{C}/u', $status)) {
                throw new InvalidArgumentException('Status contains invalid characters.');
            }
            return ['tld' => $tld, 'registrar_iana_id' => $iana === '' ? null : (int) $iana, 'status' => $status];
        } catch (InvalidArgumentException $error) {
            throw new InvalidArgumentException("CSV row $lineNumber. " . $error->getMessage());
        }
    }
}
