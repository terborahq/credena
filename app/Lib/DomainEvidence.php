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

use RuntimeException;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class DomainEvidence
{
    private const DNS_TYPES = [1 => 'A', 2 => 'NS', 5 => 'CNAME', 6 => 'SOA', 15 => 'MX', 16 => 'TXT', 28 => 'AAAA', 257 => 'CAA'];
    private const DNS_QUERIES = ['A', 'AAAA', 'NS', 'SOA', 'MX', 'TXT', 'CAA'];

    private HttpClientInterface $http;
    private HttpClientInterface $rdap;
    private array $registries = [];

    public function __construct(?HttpClientInterface $http = null)
    {
        $this->http = $http ?? HttpClient::create([], 16);
        $this->rdap = $http ?? new NoPrivateNetworkHttpClient($this->http);
    }

    /** @return array<string, array> Evidence fields keyed by normalized domain. */
    public function capture(array $domains): array
    {
        $deadline = microtime(true) + 12;
        $dns = $rdap = $networks = $evidence = [];
        foreach ($domains as $domain) {
            foreach (self::DNS_QUERIES as $type) {
                $dns[$domain][] = $this->request(
                    'https://dns.google/resolve?' . http_build_query(['name' => $domain, 'type' => $type, 'edns_client_subnet' => '0.0.0.0/0']),
                    $deadline
                );
            }
        }

        $registry = $this->registry('dns', $deadline);
        foreach ($domains as $domain) {
            $tld = substr($domain, strrpos($domain, '.') + 1);
            if (isset($registry[$tld])) {
                $rdap[$domain] = $this->request($registry[$tld] . 'domain/' . rawurlencode($domain), $deadline, rdap: true);
            }
        }
        foreach ($domains as $domain) {
            [$records, $answered] = $this->dnsRecords($dns[$domain]);
            $fields = $answered ? ['dns_records' => $this->asJson($records)] : [];
            $addresses = [];
            foreach ($records as $record) {
                if (in_array($record['type'], ['A', 'AAAA'], true) && filter_var($record['value'], FILTER_VALIDATE_IP)) {
                    $addresses[$record['value']] = ['address' => $record['value']];
                }
            }
            $evidence[$domain] = $fields + $this->registration($domain, $this->read($rdap[$domain] ?? null));
            $networks[$domain] = $addresses;
        }

        // Limit IP RDAP to a sample of public address records per domain.
        $requests = [];
        foreach ($networks as $addresses) {
            $public = array_filter(array_keys($addresses), static fn(string $ip) => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE));
            foreach (array_slice($public, 0, 2) as $ip) {
                if (!array_key_exists($ip, $requests)) {
                    $url = $this->networkService($ip, $deadline);
                    $requests[$ip] = $url === null ? null : $this->request($url . 'ip/' . $ip, $deadline, rdap: true);
                }
            }
        }
        $ipData = [];
        foreach ($requests as $ip => $response) {
            $record = $this->read($response);
            if (($record['objectClassName'] ?? null) === 'ip network') {
                $registrant = $this->entity($record, 'registrant');
                $organization = $this->vcard($registrant, 'org');
                if ($organization === null && $this->vcard($registrant, 'kind') === 'org') {
                    $organization = $this->vcard($registrant, 'fn');
                }
                $ipData[$ip] = array_filter([
                    'network' => $this->text($record['name'] ?? null, 255),
                    'country' => $this->text($record['country'] ?? null, 2),
                    'registrant' => $organization,
                ]);
            }
        }
        foreach ($networks as $domain => $addresses) {
            if (!$addresses) {
                continue;
            }
            $operators = [];
            foreach ($addresses as $ip => &$address) {
                $address += $ipData[$ip] ?? [];
                if (isset($address['registrant'])) {
                    $operators[] = $address['registrant'];
                }
            }
            unset($address);
            $evidence[$domain]['ip_details'] = $this->asJson(array_values($addresses));
            if (count($operators) === count($addresses) && count(array_unique($operators)) === 1) {
                $evidence[$domain]['hosting_provider'] = mb_substr($operators[0], 0, 239) . ' (IP registrant)';
            }
        }

        foreach ($evidence as $domain => $fields) {
            if ($fields === []) {
                unset($evidence[$domain]);
            } else {
                $evidence[$domain]['captured_at'] = time();
            }
        }
        return $evidence;
    }

    private function dnsRecords(array $responses): array
    {
        $records = [];
        $answered = false;
        foreach ($responses as $response) {
            $result = $this->read($response);
            if (!in_array($result['Status'] ?? null, [0, 3], true)) {
                continue;
            }
            $answered = true;
            foreach (array_slice(is_array($result['Answer'] ?? null) ? $result['Answer'] : [], 0, 40) as $answer) {
                $type = $answer['type'] ?? null;
                $name = $this->text($answer['name'] ?? null, 253);
                $value = $this->text($answer['data'] ?? null, 1024);
                if (is_int($type) && isset(self::DNS_TYPES[$type]) && $name !== null && $value !== null) {
                    $record = ['type' => self::DNS_TYPES[$type], 'name' => $name, 'value' => $value, 'ttl' => (int) ($answer['TTL'] ?? 0)];
                    $records[$record['type'] . "\0$name\0$value"] = $record;
                }
            }
        }
        return [array_slice(array_values($records), 0, 40), $answered];
    }

    private function registration(string $domain, ?array $data): array
    {
        if (($data['objectClassName'] ?? null) !== 'domain'
            || strtolower(rtrim((string) ($data['ldhName'] ?? ''), '.')) !== $domain) {
            return [];
        }
        $registrar = $this->entity($data, 'registrar');
        $abuse = $this->entity($registrar, 'abuse') ?? $this->entity($data, 'abuse');
        $email = $this->vcard($abuse, 'email');
        $status = [];
        foreach (array_slice(is_array($data['status'] ?? null) ? $data['status'] : [], 0, 30) as $item) {
            if ($value = $this->text($item, 80)) {
                $status[] = $value;
            }
        }
        $events = [];
        foreach (array_slice(is_array($data['events'] ?? null) ? $data['events'] : [], 0, 30) as $event) {
            $action = $this->text($event['eventAction'] ?? null, 80);
            $date = $this->text($event['eventDate'] ?? null, 64);
            if ($action !== null && $date !== null) {
                $events[] = ['eventAction' => $action, 'eventDate' => $date];
            }
        }
        return array_filter([
            'registration_source' => 'rdap',
            'registrar' => $this->vcard($registrar, 'fn') ?? $this->vcard($registrar, 'org'),
            'contact_email' => filter_var($email, FILTER_VALIDATE_EMAIL) ?: null,
            'domain_statuses' => $status ? $this->asJson($status) : null,
            'registration_dates' => $events ? $this->asJson($events) : null,
        ]);
    }

    private function entity(?array $record, string $role): ?array
    {
        foreach (is_array($record['entities'] ?? null) ? $record['entities'] : [] as $entity) {
            if (is_array($entity['roles'] ?? null) && in_array($role, $entity['roles'], true)) {
                return $entity;
            }
        }
        return null;
    }

    private function vcard(?array $entity, string $property): ?string
    {
        $properties = $entity['vcardArray'][1] ?? null;
        foreach (is_array($properties) ? $properties : [] as $field) {
            if (($field[0] ?? null) === $property && is_array($field)) {
                $value = $field[3] ?? null;
                if (is_array($value)) {
                    $value = implode(' ', array_filter($value, 'is_string'));
                }
                if ($text = $this->text($value, $property === 'email' ? 254 : 255)) {
                    return $text;
                }
            }
        }
        return null;
    }

    private function registry(string $key, float $deadline): array
    {
        if (!array_key_exists($key, $this->registries)) {
            $data = $this->read($this->request("https://data.iana.org/rdap/$key.json", $deadline));
            $services = [];
            foreach (is_array($data['services'] ?? null) ? $data['services'] : [] as $service) {
                if (!is_array($service[0] ?? null) || !is_array($service[1] ?? null)) {
                    continue;
                }
                $urls = array_filter($service[1], static fn($url) => is_string($url) && str_starts_with($url, 'https://'));
                $url = reset($urls);
                if ($url === false) {
                    continue;
                }
                foreach ($service[0] as $value) {
                    if (is_string($value)) {
                        $services[$value] = rtrim($url, '/') . '/';
                    }
                }
            }
            if ($data !== null) {
                $this->registries[$key] = $services;
            }
            return $services;
        }
        return $this->registries[$key];
    }

    private function networkService(string $ip, float $deadline): ?string
    {
        $services = $this->registry(str_contains($ip, ':') ? 'ipv6' : 'ipv4', $deadline);
        $service = null;
        $best = -1;
        foreach ($services as $range => $url) {
            [, $bits] = array_pad(explode('/', $range, 2), 2, '');
            if (ctype_digit($bits) && (int) $bits > $best && IpUtils::checkIp($ip, $range)) {
                $service = $url;
                $best = (int) $bits;
            }
        }
        return $service;
    }

    private function request(string $url, float $deadline, bool $rdap = false): ?ResponseInterface
    {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) {
            return null;
        }
        try {
            return ($rdap ? $this->rdap : $this->http)->request('GET', $url, [
                'timeout' => min($remaining, 5.0),
                'max_duration' => min($remaining, 6.0),
                'max_redirects' => 0,
                'http_version' => '1.1',
                'headers' => ['Accept' => 'application/rdap+json, application/json'],
                'on_progress' => static function (int $bytes) use ($deadline): void {
                    if ($bytes > 512 * 1024 || microtime(true) >= $deadline) {
                        throw new RuntimeException('Evidence lookup exceeded its limits.');
                    }
                },
            ]);
        } catch (ExceptionInterface) {
            return null;
        }
    }

    private function read(?ResponseInterface $response): ?array
    {
        try {
            if ($response !== null && $response->getStatusCode() === 200) {
                return $response->toArray(false);
            }
        } catch (ExceptionInterface) {
            // Evidence from other endpoints remains usable.
        } finally {
            $response?->cancel();
        }
        return null;
    }

    private function text(mixed $value, int $limit): ?string
    {
        return is_string($value) ? mb_substr(trim(preg_replace('/[\p{C}]+/u', ' ', $value)), 0, $limit) ?: null : null;
    }

    private function asJson(array $values): string
    {
        return json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
