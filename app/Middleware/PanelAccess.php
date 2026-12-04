<?php

namespace App\Middleware;

use App\Auth\Auth;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as Handler;

final class PanelAccess extends Middleware
{
    public function __construct($container, private bool $adminOnly = false)
    {
        parent::__construct($container);
    }

    public function __invoke(Request $request, Handler $handler)
    {
        $account = $this->container->get('auth')->user();
        if (!$account['id']) {
            flash('error', 'Sign in to access Credena.');
            return new Response(303, ['Location' => route('login')]);
        }
        if (!$account['active']) {
            Auth::logout();
            flash('error', 'Your account needs administrator approval or is suspended.');
            return new Response(303, ['Location' => route('login')]);
        }
        if ($this->adminOnly && !$account['admin']) {
            return view(new Response(403), 'error.twig', ['message' => 'Administrator access is required.']);
        }
        return $handler->handle($request);
    }
}
