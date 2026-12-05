<?php

namespace App\Controllers;

use App\Lib\DomainCsv;
use App\Lib\Input;
use App\Models\Domains;
use App\Models\Monitoring;
use App\Monitoring\AxfrInventory;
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
            if ($source === 'registry_axfr') {
                return $this->importAxfr($response, $data);
            }
            $tlds = null;
            if ($source === 'registry_czds') {
                $names = Input::text($data['registry_tlds'] ?? null, 'Registry TLDs', 6400);
                $parts = preg_split('/[\s,;]+/u', $names, -1, PREG_SPLIT_NO_EMPTY);
                if (!$parts || count($parts) > 100) {
                    throw new InvalidArgumentException('Enter between 1 and 100 registry TLDs.');
                }
                $tlds = implode(', ', array_unique(array_map(Domains::tld(...), $parts)));
            }
            $this->store()->selectSource($source, $tlds, $this->revision($data));
        } catch (InvalidArgumentException $error) {
            $tlds = $data['registry_tlds'] ?? null;
            return $this->form($response->withStatus(422), $error->getMessage(),
                is_string($tlds) && mb_check_encoding($tlds) ? mb_substr($tlds, 0, 6400) : null);
        }
        flash('success', 'Domain source saved.');
        return $response->withHeader('Location', route('settings'))->withStatus(303);
    }

    private function importAxfr(Response $response, array $input): Response
    {
        try {
            $store = $this->store();
            $revision = $this->revision($input);
            $server = Input::text($input['axfr_ip'] ?? null, 'AXFR server IP', 45);
            $zones = AxfrInventory::zones($input['axfr_zones'] ?? null);
            ini_set('memory_limit', '2048M');
            set_time_limit(180);
            $domains = (new AxfrInventory())->fetch($server, $zones);
            $count = $store->replaceAxfr($server, $zones, $domains, $revision);
        } catch (InvalidArgumentException | RuntimeException $error) {
            return $this->form($response->withStatus(422), $error->getMessage(), axfrInput: $input);
        }
        flash('success', 'AXFR inventory imported and activated. Delegated domains: ' . number_format($count) . '.');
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

    private function form(Response $response, ?string $error = null, ?string $tlds = null, array $axfrInput = []): Response
    {
        $settings = (new Monitoring(pdo()))->settings();
        return view($response, 'settings.twig', [
            'settings' => $settings, 'sources' => Monitoring::SOURCES, 'error' => $error,
            'tlds' => $tlds ?? $settings['registry_tlds'] ?? '',
            'axfrInput' => array_filter(array_intersect_key($axfrInput, ['axfr_ip' => true, 'axfr_zones' => true]), 'is_string'),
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
