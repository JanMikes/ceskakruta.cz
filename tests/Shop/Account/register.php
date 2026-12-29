<?php

declare(strict_types=1);

/**
 * One registration, run as a process by RegistrationInParallelTest.
 * Usage: php register.php <e-mail>
 */

use CeskaKruta\Web\CeskaKrutaKernel;
use CeskaKruta\Web\Message\RegisterUser;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__, 3) . '/.env');

/** @var array{string, string} $arguments */
$arguments = $_SERVER['argv'];

$kernel = new CeskaKrutaKernel('test', true);
$kernel->boot();
/** @var ContainerInterface $container also with private services, only in the test environment */
$container = $kernel->getContainer()->get('test.service_container'); // @phpstan-ignore symfonyContainer.serviceNotFound

$request = Request::create('/registrace', 'POST');
$request->setSession(new Session(new MockArraySessionStorage()));
$container->get(RequestStack::class)->push($request); // @phpstan-ignore symfonyContainer.privateService

try {
    $container->get(MessageBusInterface::class)->dispatch(new RegisterUser($arguments[1], 'heslo-123', null, null)); // @phpstan-ignore symfonyContainer.privateService
    echo 'registered';
} catch (HandlerFailedException $exception) {
    echo ($exception->getPrevious() ?? $exception)::class;
}
