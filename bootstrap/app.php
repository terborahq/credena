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

use App\Auth\Auth;
use App\Lib\CaseAction;
use App\Lib\DomainEvidence;
use App\Models\CaseStore;
use DI\Container;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Csrf\Guard;
use Slim\Factory\AppFactory;
use Slim\Views\Twig;
use Twig\TwigFunction;

require __DIR__ . '/config.php';

ini_set('display_errors', '0');
ini_set('log_errors', '1');
header_remove('X-Powered-By');
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Lax');
$localHttp = envi('APP_ENV') === 'local' && envi('ALLOW_INSECURE_LOCAL') === 'true';
ini_set('session.cookie_secure', $localHttp ? '0' : '1');
session_name('credena');
$sessionPath = dirname(__DIR__) . '/var/sessions';
if (!is_dir($sessionPath) && !mkdir($sessionPath, 0700, true) && !is_dir($sessionPath)) {
    throw new RuntimeException('Could not create the session directory.');
}
session_save_path($sessionPath);
session_start();

require __DIR__ . '/database.php';

$container = new Container();
AppFactory::setContainer($container);
$app = AppFactory::create();
$container->set('router', $app->getRouteCollector()->getRouteParser());
$container->set('pdo', $pdo);
$container->set('db', $db);
$container->set('pinga', static fn() => new \Pinga\Auth\Auth($pdo));
$container->set('auth', static fn() => new Auth());
$container->set('flash', static fn() => new Slim\Flash\Messages());
$container->set(CaseStore::class, static fn() => new CaseStore($pdo, new DomainEvidence()));

$container->set('view', static function () use ($container) {
    $view = Twig::create(dirname(__DIR__) . '/resources/views', [
        'cache' => envi('APP_ENV') === 'local' ? false : dirname(__DIR__) . '/var/twig',
    ]);
    $twig = $view->getEnvironment();
    $twig->addGlobal('flash', $container->get('flash'));
    $twig->addGlobal('auth', $container->get('auth')->user());
    $twig->addGlobal('canRegister', envi('ALLOW_REGISTRATION', 'true') === 'true' && envi('MAIL_DRIVER') === 'smtp');
    $twig->addGlobal('hasAbuseContact', trim(envi('ABUSE_OPERATOR_NAME', '')) !== '' || trim(envi('ABUSE_CONTACT_EMAIL', '')) !== '');
    $twig->addGlobal('catalog', [
        'categories' => \App\Models\Catalog::CATEGORIES, 'priorities' => \App\Models\Catalog::PRIORITIES,
        'statuses' => \App\Models\Catalog::STATUSES, 'dispositions' => \App\Models\Catalog::DISPOSITIONS,
        'sources' => \App\Models\Catalog::SOURCES, 'registrationSources' => \App\Models\Catalog::REGISTRATION_SOURCES,
        'actions' => \App\Models\Catalog::ACTIONS, 'outcomes' => \App\Models\Catalog::OUTCOMES, 'events' => \App\Models\Catalog::EVENTS,
    ]);
    $twig->addGlobal('caseAction', ['evidence' => CaseAction::EVIDENCE, 'decisions' => CaseAction::DECISIONS,
        'delivery' => CaseAction::DELIVERY, 'verification' => CaseAction::VERIFICATION, 'detailLabels' => CaseAction::DETAIL_LABELS]);
    $twig->addFunction(new TwigFunction('action_details', CaseAction::auditDetails(...)));
    $twig->addGlobal('now', time());
    $twig->addFilter(new \Twig\TwigFilter('pretty_json', static function (string $value): string {
        $decoded = json_decode($value);
        return $decoded === null ? $value : json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }));
    $twig->addFunction(new TwigFunction('duration', static function (int $seconds): string {
        $seconds = max(0, $seconds);
        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        return $days ? "$days d $hours h" : ($hours ? "$hours h $minutes min" : ($minutes ? "$minutes min" : '< 1 min'));
    }));
    $twig->addFunction(new TwigFunction('route', 'route'));
    return $view;
});
$container->set('csrf', static function () use ($app) {
    $guard = new Guard($app->getResponseFactory());
    $guard->setPersistentTokenMode(true);
    return $guard;
});

$app->add(new App\Middleware\CsrfViewMiddleware($container));
$app->add(function (ServerRequestInterface $request, RequestHandlerInterface $handler) use ($container) {
    $path = $request->getUri()->getPath();
    if ($request->getMethod() === 'POST' && str_starts_with($path, '/webauthn/')) {
        $parts = parse_url(envi('APP_URL', 'http://localhost:8080'));
        $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        if (!hash_equals($origin, $request->getHeaderLine('Origin')) ||
            !str_starts_with(strtolower($request->getHeaderLine('Content-Type')), 'application/json')) {
            return (new Nyholm\Psr7\Response(403))->withHeader('Content-Type', 'application/json');
        }
        return $handler->handle($request);
    }
    return $container->get('csrf')->process($request, $handler);
});
$app->addBodyParsingMiddleware();
$app->addRoutingMiddleware();
$errors = $app->addErrorMiddleware(false, true, false);
$errors->setErrorHandler(Slim\Exception\HttpNotFoundException::class, fn() =>
    new Nyholm\Psr7\Response(404, ['Content-Type' => 'text/plain; charset=utf-8'], 'Page not found.'));
$app->add(function (ServerRequestInterface $request, RequestHandlerInterface $handler) {
    return $handler->handle($request)
        ->withHeader('Cache-Control', 'no-store')
        ->withHeader('Referrer-Policy', 'no-referrer')
        ->withHeader('X-Content-Type-Options', 'nosniff')
        ->withHeader('X-Frame-Options', 'DENY')
        ->withHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
});

require dirname(__DIR__) . '/routes/web.php';
