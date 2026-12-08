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

use App\Controllers\Auth\AuthController;
use App\Controllers\Auth\PasswordController;
use App\Controllers\CasesController;
use App\Controllers\EvidenceController;
use App\Controllers\FeedsController;
use App\Controllers\HomeController;
use App\Controllers\MonitoringController;
use App\Controllers\ProfileController;
use App\Controllers\PublicAbuseController;
use App\Controllers\ReportArchiveController;
use App\Controllers\ReportsController;
use App\Controllers\ShareController;
use App\Controllers\StatisticsController;
use App\Controllers\UsersController;
use App\Middleware\PanelAccess;

$app->get('/', HomeController::class . ':index')->setName('index');
$app->get('/login', AuthController::class . ':createLogin')->setName('login');
$app->post('/login', AuthController::class . ':login');
$app->get('/register', AuthController::class . ':createRegister')->setName('register');
$app->post('/register', AuthController::class . ':register');
$app->map(['GET', 'POST'], '/verify-email', AuthController::class . ':verifyEmail')->setName('verify.email');
$app->map(['GET', 'POST'], '/verify-email-resend', AuthController::class . ':verifyEmailResend')->setName('verify.email.resend');
$app->get('/forgot-password', PasswordController::class . ':createForgotPassword')->setName('forgot.password');
$app->post('/forgot-password', PasswordController::class . ':forgotPassword');
$app->map(['GET', 'POST'], '/reset-password', PasswordController::class . ':resetPassword')->setName('reset.password');
$app->post('/webauthn/login/challenge', AuthController::class . ':getLoginChallenge');
$app->post('/webauthn/login/verify', AuthController::class . ':verifyLogin');
$app->map(['GET', 'POST'], '/share/{token:[a-f0-9]{64}}', ShareController::class . ':show')->setName('share');
$app->get('/abuse', PublicAbuseController::class . ':index')->setName('abuse');
$app->get('/abuse/challenge', PublicAbuseController::class . ':challenge')->setName('abuse.challenge');
$app->get('/abuse/receipt', PublicAbuseController::class . ':receipt')->setName('abuse.receipt');
$app->post('/abuse', PublicAbuseController::class . ':submit')->setName('abuse.submit');

$app->group('', function ($routes) {
    $routes->get('/dashboard', HomeController::class . ':dashboard')->setName('home');
    $routes->get('/domains', MonitoringController::class . ':domains')->setName('domains');
    $routes->get('/settings/feeds', FeedsController::class . ':index')->setName('feeds');
    $routes->get('/settings', MonitoringController::class . ':settings')->setName('settings');
    $routes->get('/cases', CasesController::class . ':index')->setName('cases');
    $routes->map(['GET', 'POST'], '/cases/new', CasesController::class . ':create')->setName('case.new');
    $routes->get('/cases/{reference:CR-[A-F0-9]{12}}', CasesController::class . ':show')->setName('case');
    $routes->post('/cases/{reference:CR-[A-F0-9]{12}}/change/{operation:[a-z-]+}', CasesController::class . ':change')->setName('case.change');
    $routes->get('/cases/{reference:CR-[A-F0-9]{12}}/domains/{domain:[0-9]+}', EvidenceController::class . ':show')->setName('domain');
    $routes->post('/cases/{reference:CR-[A-F0-9]{12}}/domains/{domain:[0-9]+}/{operation:[a-z-]+}', EvidenceController::class . ':change')->setName('domain.change');
    $routes->get('/reports', ReportsController::class . ':index')->setName('reports');
    $routes->post('/reports/pdf', ReportsController::class . ':download')->setName('reports.pdf');
    $routes->get('/reports/archive', ReportArchiveController::class . ':index')->setName('reports.archive');
    $routes->get('/reports/archive/{id:[a-f0-9]{32}}', ReportArchiveController::class . ':show')->setName('reports.archive.show');
    $routes->get('/reports/archive/{id:[a-f0-9]{32}}/{format:pdf|csv}', ReportArchiveController::class . ':download')->setName('reports.archive.download');
    $routes->get('/statistics', StatisticsController::class . ':index')->setName('statistics');
    $routes->get('/statistics/report.csv', StatisticsController::class . ':export')->setName('statistics.export');
    $routes->get('/profile', ProfileController::class . ':index')->setName('profile');
    $routes->post('/profile', ProfileController::class . ':rename');
    $routes->post('/profile/totp', ProfileController::class . ':totp')->setName('profile.totp');
    $routes->post('/profile/logout-everywhere', ProfileController::class . ':logoutElsewhere')->setName('profile.logout.everywhere');
    $routes->get('/webauthn/register/challenge', ProfileController::class . ':getRegistrationChallenge');
    $routes->post('/webauthn/register/verify', ProfileController::class . ':verifyRegistration');
    $routes->post('/change-password', PasswordController::class . ':changePassword')->setName('change.password');
    $routes->post('/logout', AuthController::class . ':logout')->setName('logout');
})->add(new PanelAccess($container));

$app->group('', function ($routes) {
    $routes->post('/reports/archive', ReportArchiveController::class . ':issue')->setName('reports.archive.issue');
    $routes->post('/reports/archive/{id:[a-f0-9]{32}}/correct', ReportArchiveController::class . ':correct')->setName('reports.archive.correct');
    $routes->post('/settings/source', MonitoringController::class . ':save')->setName('settings.source');
    $routes->post('/settings/domains/import', MonitoringController::class . ':import')->setName('settings.import');
    $routes->get('/users', UsersController::class . ':index')->setName('users');
    $routes->map(['GET', 'POST'], '/users/new', UsersController::class . ':create')->setName('user.new');
    $routes->map(['GET', 'POST'], '/users/{id:[0-9]+}', UsersController::class . ':edit')->setName('user.edit');
})->add(new PanelAccess($container, true));
