<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Controller;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Called by Docker and the reverse proxy. Says only that PHP answers: no database and no session (firewall `health_check`),
 * so a problem of the database does not make the proxy take the container away.
 */
final class LivenessController
{
    #[Route(path: '/-/health-check/liveness', name: 'health_check_liveness', methods: ['GET'])]
    public function __invoke(): Response
    {
        return new Response('OK', headers: ['Content-Type' => 'text/plain']);
    }
}
