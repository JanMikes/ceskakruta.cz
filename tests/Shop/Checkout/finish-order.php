<?php

declare(strict_types=1);

/**
 * One click on "Závazně objednat" with a real session in the database, run as a process by FinishOrderTwiceTest.
 * Usage: php finish-order.php [session id], without it only fills the cart of a new session and prints its id
 */

use CeskaKruta\Web\CeskaKrutaKernel;
use CeskaKruta\Web\FormData\OrderFormData;
use CeskaKruta\Web\Services\Cart\CartStorage;
use CeskaKruta\Web\Value\CartItem;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__, 3) . '/.env');

/** @var array{string, 1?: string} $arguments */
$arguments = $_SERVER['argv'];

$kernel = new CeskaKrutaKernel('test', true);
$kernel->boot();
/** @var ContainerInterface $container also with private services, only in the test environment */
$container = $kernel->getContainer()->get('test.service_container'); // @phpstan-ignore symfonyContainer.serviceNotFound

$session = new Session(new NativeSessionStorage(['use_cookies' => 0], $container->get(PdoSessionHandler::class)));
$session->setId($arguments[1] ?? '');

$request = Request::create('/objednat', 'POST', ['_token' => 'csrf-token'], [$session->getName() => $session->getId()], server: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
$request->setSession($session);

if (!isset($arguments[1])) {
    $container->get(RequestStack::class)->push($request); // @phpstan-ignore symfonyContainer.privateService
    $cart = $container->get(CartStorage::class);
    $cart->addItem(new CartItem(100, 1));
    $cart->storePickupPlace(1);
    $cart->storeDate(new DateTimeImmutable('tuesday +2 weeks'));
    $cart->storeOrderData(new OrderFormData('Dvojklik', 'dvojklik@finish.test', '+420600111222'));
    echo $session->getId();
    $session->save();
    exit;
}

$response = $kernel->handle($request);
$session->save();
echo $response->getStatusCode(), ' ', $response->headers->get('Location');
