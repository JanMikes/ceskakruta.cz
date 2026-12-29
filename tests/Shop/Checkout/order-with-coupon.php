<?php

declare(strict_types=1);

/**
 * One customer finishing an order with a coupon, run as a process by CouponUsageLimitInParallelTest.
 * Usage: php order-with-coupon.php <e-mail> <coupon code>
 */

use CeskaKruta\Web\CeskaKrutaKernel;
use CeskaKruta\Web\FormData\OrderFormData;
use CeskaKruta\Web\Message\CreateOrder;
use CeskaKruta\Web\Services\Cart\CartStorage;
use CeskaKruta\Web\Value\CartItem;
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

/** @var array{string, string, string} $arguments */
$arguments = $_SERVER['argv'];
[, $email, $code] = $arguments;

$kernel = new CeskaKrutaKernel('test', true);
$kernel->boot();
/** @var ContainerInterface $container also with private services, only in the test environment */
$container = $kernel->getContainer()->get('test.service_container'); // @phpstan-ignore symfonyContainer.serviceNotFound

$requestStack = $container->get(RequestStack::class); // @phpstan-ignore symfonyContainer.privateService
$cart = $container->get(CartStorage::class);
$bus = $container->get(MessageBusInterface::class); // @phpstan-ignore symfonyContainer.privateService

$request = new Request();
$request->setSession(new Session(new MockArraySessionStorage()));
$requestStack->push($request);

$cart->addItem(new CartItem(100, 1));
$cart->storePickupPlace(1);
$cart->storeDate(new DateTimeImmutable('tuesday +2 weeks'));
$cart->storeOrderData(new OrderFormData('Paralelní', $email, '+420600111222'));
$cart->storeCoupon($code);

try {
    $bus->dispatch(new CreateOrder(null));
    echo 'created';
} catch (HandlerFailedException $exception) {
    echo ($exception->getPrevious() ?? $exception)::class;
}
