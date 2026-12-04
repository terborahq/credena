<?php

namespace App\Lib;

use App\Models\Domains;
use Generator;
use InvalidArgumentException;

final class DomainCsv
{
    public const MAX_BYTES = 32 * 1024 * 1024;
    private const MAX_LINE_BYTES = 16384;
    private const HEADERS = ['domain', 'domain_name', 'domainname', 'domains', 'fqdn'];

    /** @param resource $file */
    public static function read($file): Generator
    {
        $bytes = $lineNumber = $columns = $column = 0;
        $separator = ',';
        $found = false;
        while (($line = fgets($file, self::MAX_LINE_BYTES + 2)) !== false) {
            $lineNumber++;
            $bytes += strlen($line);
            if ($bytes > self::MAX_BYTES) {
                throw new InvalidArgumentException('The CSV must be at most 32 MiB.');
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
                $header = self::findHeader($line);
                if ($header !== null) {
                    [$separator, $column, $columns] = $header;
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
                $domain = Domains::normalize($fields[$column] ?? '');
            } catch (InvalidArgumentException) {
                throw new InvalidArgumentException("CSV row $lineNumber must contain a valid domain name without a URL.");
            }
            $found = true;
            yield $domain;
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

    private static function findHeader(string $line): ?array
    {
        foreach ([',', ';', "\t"] as $separator) {
            $fields = str_getcsv($line, $separator, escape: '');
            foreach ($fields as $index => $name) {
                $header = strtolower(str_replace([' ', '-'], '_', trim($name ?? '')));
                if (in_array($header, self::HEADERS, true)) {
                    return [$separator, $index, count($fields)];
                }
            }
        }
        return null;
    }
}
