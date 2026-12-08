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

use App\Lib\AbuseChallenge;
use App\Lib\Input;
use App\Lib\Mail;
use App\Models\AbuseRateLimit;
use App\Models\CaseStore;
use App\Models\Catalog;
use App\Models\Domains;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PublicAbuseController extends Controller
{
    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:;"
        . " worker-src 'self' blob:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'; object-src 'none'";

    public function index(Request $request, Response $response): Response
    {
        return $this->form($response);
    }

    public function challenge(Request $request, Response $response): Response
    {
        if (self::operator() === null) {
            return $response->withStatus(404);
        }
        $retry = (new AbuseRateLimit(pdo()))->consume('challenge', AbuseRateLimit::client(), 60, 600);
        if ($retry > 0) {
            return $response->withStatus(429)->withHeader('Retry-After', (string) $retry);
        }
        $response->getBody()->write(AbuseChallenge::issue());
        return $response->withHeader('Content-Type', 'application/json');
    }

    public function submit(Request $request, Response $response): Response
    {
        $operator = self::operator();
        if ($operator === null) {
            return $this->form($response);
        }
        if ((int) $request->getHeaderLine('Content-Length') > 65536) {
            return $this->form($response->withStatus(413), error: 'This submission is too large.');
        }
        if (strtolower(trim(explode(';', $request->getHeaderLine('Content-Type'), 2)[0])) !== 'application/x-www-form-urlencoded') {
            return $this->form($response->withStatus(415), error: 'Submit your report using the form below.');
        }

        $input = (array) $request->getParsedBody();
        $limits = new AbuseRateLimit(pdo());
        $client = AbuseRateLimit::client();
        $retry = $limits->consume('attempt', $client, 30, 600);
        if ($retry > 0) {
            return $this->limited($response, $input, $retry);
        }

        try {
            $email = Input::email($input['reporter_email'] ?? null);
            $domains = Domains::parse(Input::text($input['domains'] ?? null, 'Domain names', 6000));
            if (count($domains) > 20) {
                throw new InvalidArgumentException('Enter up to 20 domain names per report.');
            }
            $category = Input::choice($input['category'] ?? null, Catalog::CATEGORIES, 'abuse category');
            $evidence = Input::text($input['evidence'] ?? null, 'Evidence', 5000);
            $proof = AbuseChallenge::consume($input['altcha'] ?? null);
            if ($proof === null) {
                throw new InvalidArgumentException('Complete the verification below and submit again.');
            }
        } catch (InvalidArgumentException $error) {
            return $this->form($response->withStatus(422), $input, $error->getMessage());
        }

        $retry = $limits->consume('submit', $client, 12, 3600);
        if ($retry > 0) {
            return $this->limited($response, $input, $retry);
        }
        $submission = $this->container->get(CaseStore::class)->createPublicReport($operator, $email, $domains, $category, $evidence, $proof);
        $receipt = [
            'reference' => $submission['reference'], 'operator' => $submission['operator_name'],
            'domains' => json_decode($submission['reported_domains'], true, flags: JSON_THROW_ON_ERROR),
            'submitted' => $submission['submitted_at'], 'email_sent' => false,
        ];
        $_SESSION['abuse_receipt'] = $receipt;
        if ($submission['created'] && envi('MAIL_DRIVER') === 'smtp') {
            try {
                $_SESSION['abuse_receipt']['email_sent'] = $this->emailReceipt($receipt, $submission['reporter_email'], $limits);
            } catch (\Throwable) {
                error_log('Credena could not process mail for public abuse report ' . $receipt['reference'] . '.');
            }
        }
        return $response->withHeader('Location', route('abuse.receipt'))->withStatus(303);
    }

    public function receipt(Request $request, Response $response): Response
    {
        $receipt = $_SESSION['abuse_receipt'] ?? null;
        if ($receipt === null || (int) $receipt['submitted'] < time() - 1800) {
            unset($_SESSION['abuse_receipt']);
            return $response->withHeader('Location', route('abuse'))->withStatus(303);
        }
        return view($response->withHeader('Content-Security-Policy', self::CSP), 'abuse/public.twig', ['receipt' => $receipt]);
    }

    private function limited(Response $response, array $input, int $retry): Response
    {
        return $this->form($response->withStatus(429)->withHeader('Retry-After', (string) $retry), $input,
            'Too many reports from this connection. Wait before trying again or use the email contact below if available.');
    }

    private function form(Response $response, array $input = [], ?string $error = null): Response
    {
        $fields = array_intersect_key($input, array_flip(['reporter_email', 'domains', 'category', 'evidence']));
        $values = array_filter($fields, static fn($value) => is_string($value) && mb_check_encoding($value, 'UTF-8'));
        return view($response->withHeader('Content-Security-Policy', self::CSP), 'abuse/public.twig', [
            'operator' => self::operator(), 'contact' => self::contact(), 'values' => $values, 'error' => $error,
            'categories' => ['other' => 'Other abuse or illegal activity'] + Catalog::CATEGORIES,
        ]);
    }

    private function emailReceipt(array $receipt, string $recipient, AbuseRateLimit $limits): bool
    {
        $from = ['email' => envi('MAIL_FROM_ADDRESS', ''), 'name' => envi('MAIL_FROM_NAME', 'Credena')];
        $reference = $receipt['reference'];
        $twig = $this->container->get('view');
        $sent = $limits->consume('receipt', $recipient, 4, 3600) === 0 && Mail::send("Abuse report received · $reference",
            $twig->fetch('abuse/mail-receipt.twig', $receipt), $from, ['email' => $recipient, 'name' => '']);
        $contact = self::contact();
        if ($contact !== null) {
            $link = htmlspecialchars(url('case', ['reference' => $reference]), ENT_QUOTES, 'UTF-8');
            $body = "<p>Credena received a public abuse report.</p><p><a href=\"$link\">Review $reference in Credena</a></p>";
            Mail::send("New public abuse report · $reference", $body, $from, ['email' => $contact, 'name' => $receipt['operator']]);
        }
        return $sent;
    }

    private static function operator(): ?string
    {
        $name = trim(envi('ABUSE_OPERATOR_NAME', ''));
        return $name !== '' && mb_check_encoding($name, 'UTF-8') && mb_strlen($name) <= 190 && !preg_match('/\p{Cc}/u', $name)
            ? $name : null;
    }

    private static function contact(): ?string
    {
        $email = trim(envi('ABUSE_CONTACT_EMAIL', ''));
        return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }
}
