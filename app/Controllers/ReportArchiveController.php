<?php

namespace App\Controllers;

use App\Lib\Input;
use App\Models\ReportArchive;
use InvalidArgumentException;
use Nyholm\Psr7\Stream;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class ReportArchiveController extends Controller
{
    public function index(Request $request, Response $response): Response
    {
        $page = filter_var($request->getQueryParams()['page'] ?? 1, FILTER_VALIDATE_INT) ?: 1;
        return $this->listing($response, $page);
    }

    public function show(Request $request, Response $response, array $args): Response
    {
        $issue = (new ReportArchive(pdo()))->find($args['id']);
        return $issue === null ? $this->missing($response) : $this->detail($response, $issue);
    }

    public function issue(Request $request, Response $response): Response
    {
        $input = (array) $request->getParsedBody();
        try {
            [$from, $until] = ReportArchive::period($input['from'] ?? null, $input['through'] ?? null);
            $tld = Input::text($input['tld'] ?? null, 'TLD', 64);
            $issue = (new ReportArchive(pdo()))->issue($tld, $from, $until, $this->issuer());
        } catch (InvalidArgumentException $error) {
            return $this->listing($response->withStatus(422), 1, $error->getMessage());
        }
        return $this->redirect($response, $issue['id']);
    }

    public function correct(Request $request, Response $response, array $args): Response
    {
        $store = new ReportArchive(pdo());
        $previous = $store->find($args['id']);
        if ($previous === null) {
            return $this->missing($response);
        }
        try {
            $input = (array) $request->getParsedBody();
            $reason = Input::text($input['reason'] ?? null, 'Correction reason', 500);
            $issue = $store->issue($previous['tld'] === '' ? null : $previous['tld'], (int) $previous['period_from'], (int) $previous['period_until'],
                $this->issuer(), $previous['id'], $reason);
        } catch (InvalidArgumentException $error) {
            return $this->detail($response->withStatus(422), $previous, $error->getMessage());
        }
        return $this->redirect($response, $issue['id']);
    }

    public function download(Request $request, Response $response, array $args): Response
    {
        $store = new ReportArchive(pdo());
        $issue = $store->find($args['id']);
        if ($issue === null) {
            return $this->missing($response);
        }
        $format = $args['format'];
        $start = gmdate('Y-m-d', (int) $issue['period_from']);
        $end = gmdate('Y-m-d', (int) $issue['period_until'] - 1);
        $filename = 'credena-' . ($issue['tld'] === '' ? 'workspace' : $issue['tld']) . "-$start-$end-v" . $issue['version'] . '.' . $format;
        return $response->withHeader('Content-Type', $format === 'pdf' ? 'application/pdf' : 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', "attachment; filename=\"$filename\"")
            ->withHeader('Cache-Control', 'private, no-store')
            ->withBody(Stream::create($store->artifact($issue, $format)));
    }

    private function listing(Response $response, int $page, ?string $error = null): Response
    {
        return view($response, 'report-archive.twig', (new ReportArchive(pdo()))->page($page) + [
            'error' => $error, 'from' => gmdate('Y-m-d', strtotime('first day of last month')),
            'through' => gmdate('Y-m-d', strtotime('last day of last month')),
        ]);
    }

    private function detail(Response $response, array $issue, ?string $error = null): Response
    {
        return view($response, 'report-archive.twig', [
            'issue' => $issue, 'successor' => (new ReportArchive(pdo()))->successor($issue['id']), 'error' => $error,
        ]);
    }

    private function issuer(): string
    {
        $user = $this->container->get('auth')->user();
        return $user['username'] . ' (#' . $user['id'] . ')';
    }

    private function missing(Response $response): Response
    {
        return view($response->withStatus(404), 'error.twig', ['message' => 'Archived report not found.']);
    }

    private function redirect(Response $response, string $id): Response
    {
        return $response->withHeader('Location', route('reports.archive.show', ['id' => $id]))->withStatus(303);
    }
}
