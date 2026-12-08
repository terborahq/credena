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

namespace App\Controllers;

use App\Lib\DomainCsv;
use App\Lib\Input;
use App\Models\Domains;
use App\Models\Monitoring;
use App\Monitoring\AxfrInventory;
use App\Monitoring\CzdsCredentials;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;

final class MonitoringController extends Controller
{
    public function domains(Request $request, Response $response): Response
    {
        $store = new Monitoring(pdo());
        $settings = $store->settings();
        $query = $request->getQueryParams();
        $error = null;
        $search = '';
        try {
            $search = Input::text($query['q'] ?? null, 'Search', 253, false) ?? '';
            if ($search !== '') {
                $search = strtolower($search);
                if (!preg_match('/^[a-z0-9.-]+$/D', $search)) {
                    $search = idn_to_ascii($search, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
                }
                if (!$search || !preg_match('/^[a-z0-9.-]{1,253}$/D', $search)) {
                    throw new InvalidArgumentException('Search by a domain name or part of a domain name.');
                }
            }
        } catch (InvalidArgumentException $exception) {
            $search = '';
            $error = $exception->getMessage();
            $response = $response->withStatus(422);
        }
        $page = filter_var($query['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1;
        $list = $settings === null
            ? ['domains' => [], 'total' => 0, 'page' => 1, 'pages' => 1, 'offset' => 0]
            : $store->page($search, $page);
        return view($response, 'domains.twig', $list + [
            'settings' => $settings, 'sources' => Monitoring::SOURCES, 'search' => $search, 'error' => $error,
        ]);
    }

    public function settings(Request $request, Response $response): Response
    {
        return $this->form($response);
    }

    public function save(Request $request, Response $response): Response
    {
        $data = (array) $request->getParsedBody();
        try {
            $source = Input::choice($data['source'] ?? null, Monitoring::SOURCES, 'domain source');
            $store = $this->store();
            $revision = $this->revision($data);
            if ($source === 'registry_axfr') {
                $server = AxfrInventory::serverAddress($data['axfr_ip'] ?? null);
                $zones = AxfrInventory::zones($data['axfr_zones'] ?? null);
                sort($zones, SORT_STRING);
                $store->configureAxfr($server, implode(', ', $zones), $revision);
            } elseif ($source === 'registry_czds') {
                $names = Input::text($data['registry_tlds'] ?? null, 'Registry TLDs', 6400);
                $parts = preg_split('/[\s,;]+/u', $names, -1, PREG_SPLIT_NO_EMPTY);
                if (!$parts || count($parts) > 100) {
                    throw new InvalidArgumentException('Enter between 1 and 100 registry TLDs.');
                }
                $tlds = array_unique(array_map(Domains::tld(...), $parts));
                sort($tlds, SORT_STRING);
                $email = Input::email($data['czds_email'] ?? null);
                $ciphertext = CzdsCredentials::encrypt($data['czds_password'] ?? '', $email);
                $store->configureCzds(implode(', ', $tlds), $email, $ciphertext, $revision);
            } else {
                $store->selectSource($source, $revision);
            }
        } catch (InvalidArgumentException | RuntimeException $error) {
            if ($error instanceof \PDOException) {
                throw $error;
            }
            return $this->form($response->withStatus(422), $error->getMessage(), $data);
        }
        $queued = in_array($source, ['registry_axfr', 'registry_czds'], true);
        flash('success', $queued ? 'Domain source saved. The hourly worker will import the zones on its next run.' : 'Domain source saved.');
        return $response->withHeader('Location', route('settings'))->withStatus(303);
    }

    public function import(Request $request, Response $response): Response
    {
        try {
            $upload = $request->getUploadedFiles()['csv'] ?? null;
            if ($upload instanceof UploadedFileInterface
                && in_array($upload->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                throw new InvalidArgumentException('The CSV exceeds the upload limit for this server.');
            }
            if (!$upload instanceof UploadedFileInterface || $upload->getError() !== UPLOAD_ERR_OK) {
                throw new InvalidArgumentException('Choose a CSV file and try again.');
            }
            if ($upload->getSize() > DomainCsv::MAX_BYTES) {
                throw new InvalidArgumentException('The CSV must be at most ' . DomainCsv::MAX_MIB . ' MiB.');
            }
            $store = $this->store();
            $revision = $this->revision((array) $request->getParsedBody());
            $file = $upload->getStream()->detach();
            if (!is_resource($file)) {
                throw new InvalidArgumentException('The CSV could not be opened. Try uploading it again.');
            }
            try {
                ini_set('memory_limit', '2048M');
                set_time_limit(600);
                $count = $store->mergeCsv(DomainCsv::read($file), $revision);
            } finally {
                fclose($file);
            }
        } catch (InvalidArgumentException $error) {
            return $this->form($response->withStatus(422), $error->getMessage());
        }
        flash('success', 'CSV import complete. The inventory contains ' . number_format($count) . ($count === 1 ? ' domain.' : ' domains.'));
        return $response->withHeader('Location', route('settings'))->withStatus(303);
    }

    private function form(Response $response, ?string $error = null, array $submitted = []): Response
    {
        $settings = (new Monitoring(pdo()))->settings();
        $input = [];
        foreach (['registry_tlds' => 6400, 'czds_email' => 249, 'axfr_ip' => 45, 'axfr_zones' => 6400] as $field => $limit) {
            $value = $submitted[$field] ?? null;
            if (is_string($value) && mb_check_encoding($value)) {
                $input[$field] = mb_substr($value, 0, $limit);
            }
        }
        return view($response, 'settings.twig', [
            'settings' => $settings, 'sources' => Monitoring::SOURCES, 'error' => $error,
            'input' => $input,
            'caddyAddress' => filter_var($_SERVER['SERVER_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null,
            'csvMaxMiB' => DomainCsv::MAX_MIB,
        ]);
    }

    private function store(): Monitoring
    {
        $store = new Monitoring(pdo());
        if ($store->settings() === null) {
            throw new InvalidArgumentException('Apply the Credena database upgrade to configure monitoring.');
        }
        return $store;
    }

    private function revision(array $input): int
    {
        $revision = filter_var($input['revision'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($revision === false) {
            throw new InvalidArgumentException('Reload Settings and try again.');
        }
        return $revision;
    }
}
