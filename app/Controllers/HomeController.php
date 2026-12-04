<?php

namespace App\Controllers;

use App\Models\CaseStore;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class HomeController extends Controller
{
    public function index(Request $request, Response $response): Response
    {
        $name = $this->container->get('auth')->user()['active'] ? 'home' : 'login';
        return $response->withHeader('Location', route($name))->withStatus(303);
    }

    public function dashboard(Request $request, Response $response): Response
    {
        return view($response, 'dashboard.twig', $this->container->get(CaseStore::class)->dashboard((int) auth()->getUserId()));
    }

    public function theme(Request $request, Response $response): Response
    {
        $_SESSION['screen_mode'] = ($_SESSION['screen_mode'] ?? 'light') === 'dark' ? 'light' : 'dark';
        $allowed = ['home', 'cases', 'reports', 'statistics', 'profile', 'users'];
        $return = ((array) $request->getParsedBody())['next'] ?? '';
        return $response->withHeader('Location', route(in_array($return, $allowed, true) ? $return : 'home'))->withStatus(303);
    }
}
