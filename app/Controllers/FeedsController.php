<?php

namespace App\Controllers;

use App\Models\Monitoring;
use App\Monitoring\FeedRegistry;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class FeedsController extends Controller
{
    public function index(Request $request, Response $response): Response
    {
        $monitoring = new Monitoring(pdo());
        $feeds = [];
        foreach (FeedRegistry::discover() as $key => $feed) {
            $name = $feed->name();
            $feeds[] = [
                'key' => $key, 'name' => $name, 'reference' => $feed->reference(),
                'ready' => $feed->ready(), 'configuration' => $feed->configuration(), 'run' => $monitoring->latestRun($key),
            ];
        }
        return view($response, 'feeds.twig', ['feeds' => $feeds]);
    }
}
