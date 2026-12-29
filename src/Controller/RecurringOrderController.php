<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Controller;

use CeskaKruta\Web\Exceptions\CoolBalikUnavailable;
use CeskaKruta\Web\Exceptions\InvalidRecurringOrderAmount;
use CeskaKruta\Web\Exceptions\RecurringOrderDayWithoutDelivery;
use CeskaKruta\Web\Exceptions\UnsupportedDeliveryToPostalCode;
use CeskaKruta\Web\Message\DetectUserDeliveryPlace;
use CeskaKruta\Web\Message\SaveRecurringOrder;
use CeskaKruta\Web\Message\SaveRecurringOrderExtras;
use CeskaKruta\Web\Query\GetBannedProductIds;
use CeskaKruta\Web\Query\GetPlaces;
use CeskaKruta\Web\Query\GetProducts;
use CeskaKruta\Web\Repository\RecurringOrderRepository;
use CeskaKruta\Web\Repository\RecurringOrderSkipRepository;
use CeskaKruta\Web\Services\CeskaKrutaDelivery;
use CeskaKruta\Web\Services\Security\SentForm;
use CeskaKruta\Web\Services\WholesaleDelivery;
use CeskaKruta\Web\Services\CoolBalikDelivery;
use CeskaKruta\Web\Services\OrderingDeadline;
use CeskaKruta\Web\Services\RecurringOrderDays;
use CeskaKruta\Web\Value\Product;
use CeskaKruta\Web\Value\RecurringOrder\RecurringOrderAmount;
use CeskaKruta\Web\Value\User;
use CeskaKruta\Web\Value\Week;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class RecurringOrderController extends AbstractController
{
    public function __construct(
        readonly private GetProducts $getProducts,
        readonly private GetBannedProductIds $getBannedProductIds,
        readonly private RecurringOrderRepository $recurringOrderRepository,
        readonly private RecurringOrderSkipRepository $recurringOrderSkipRepository,
        readonly private MessageBusInterface $bus,
        readonly private CeskaKrutaDelivery $ceskaKrutaDelivery,
        readonly private WholesaleDelivery $wholesaleDelivery,
        readonly private CoolBalikDelivery $coolBalikDelivery,
        readonly private OrderingDeadline $orderingDeadline,
        readonly private GetPlaces $getPlaces,
        readonly private RecurringOrderDays $recurringOrderDays,
        private readonly SentForm $sentForm,
    ) {
    }

    #[Route(path: '/uzivatel/pravidelne-objednavky', name: 'user_recurring_order')]
    public function __invoke(#[CurrentUser] User $loggedUser, Request $request): Response
    {
        $deliveryPlacesIds = [
            CeskaKrutaDelivery::DELIVERY_PLACE_ID,
            CoolBalikDelivery::DELIVERY_PLACE_ID,
        ];

        if ($loggedUser->hasFilledDeliveryAddress() === false) {
            $this->addFlash('warning', 'Prosím, vyplňte si doručovací adresu!');

            return $this->redirectToRoute('edit_user_info');
        }

        $placeId = $loggedUser->preferredPlaceId;

        $place = $placeId !== null ? $this->getPlaces->oneById($placeId) : null;

        // The customer can not choose the delivery, it is agreed with the shop. It must not be changed for good when the place
        // is only switched off for a while.
        if ($place === null && $placeId !== null && $this->getPlaces->isDelivery($placeId)) {
            $this->addFlash('warning', 'Váš způsob dodání teď není v provozu, pravidelné objednávky se proto nevytvářejí. Kontaktujte nás prosím.');

            return $this->redirectToRoute('user_my_account');
        }

        if ($place === null || ($place->allowOnlyWholesale === false && in_array($placeId, $deliveryPlacesIds, true) === false)) {
            try {
                $this->bus->dispatch(
                    new DetectUserDeliveryPlace($loggedUser->id),
                );

                return $this->redirectToRoute('user_recurring_order');
            } catch (HandlerFailedException $handlerFailedException) {
                $previousException = $handlerFailedException->getPrevious();

                if ($previousException instanceof UnsupportedDeliveryToPostalCode) {
                    $this->addFlash('warning', 'Na vámi vyplněnou doručovací adresu bohužel nerozvážíme, prosím, vyberte jinou adresu!');

                    return $this->redirectToRoute('edit_user_info');
                } elseif ($previousException instanceof CoolBalikUnavailable) {
                    $this->addFlash('warning', CoolBalikUnavailable::MESSAGE_FOR_CUSTOMER);

                    return $this->redirectToRoute('user_my_account');
                } else {
                    throw $handlerFailedException;
                }
            }
        }

        $products = $this->getProducts->all();
        $products = array_filter($products, function(Product $product): bool {
            // Include non-turkey products and only turkeyType 2 (exclude turkeyType 1)
            return !$product->isTurkey || ($product->turkeyType === 2 && $product->isHalf === false);
        });

        $bannedProductIds = $this->getBannedProductIds->forUser($loggedUser->id);
        $products = array_filter($products, static fn(Product $product): bool => !in_array($product->id, $bannedProductIds, true));

        $ordersByDay = $this->recurringOrderRepository->getForUserByDay($loggedUser->id);
        $activeSkips = $this->recurringOrderSkipRepository->getActiveSkipsForUser($loggedUser->id);

        /** @var null|string $day */
        $day = $request->query->get('day');
        $isDayDelivered = $place->deliversOn((int) $day);

        if ($day !== null && $request->isMethod('POST') && !$this->sentForm->isValid($request)) {
            return $this->redirectToRoute('user_recurring_order', ['day' => $day]);
        }

        if ($day !== null && !$isDayDelivered && $request->isMethod('POST')) {
            $this->addFlash('warning', RecurringOrderDayWithoutDelivery::MESSAGE_FOR_CUSTOMER);

            return $this->redirectToRoute('user_recurring_order');
        }

        if ($day !== null && $request->isMethod('POST')) {
            // Handle regular recurring order items
            /** @var array<int, array{amount: array<string, string>, note: null|string, is_sliced?: bool, is_packed?: bool}> $items */
            $items = $request->request->all('item');

            // Handle extra items (one-time only)
            /** @var array<int, array{amount: array<string, string>, note: null|string, is_sliced?: bool, is_packed?: bool}> $extraItems */
            $extraItems = $request->request->all('extra_item');

            try {
                // Both before saving: they are saved separately, the message must not be about a half of the form
                foreach ([...$items, ...$extraItems] as $item) {
                    RecurringOrderAmount::fromForm($item['amount']);
                }
            } catch (InvalidRecurringOrderAmount) {
                $this->addFlash('danger', InvalidRecurringOrderAmount::MESSAGE_FOR_CUSTOMER);

                return $this->redirectToRoute('user_recurring_order', ['day' => $day]);
            }

            if (!empty($items)) {
                $this->bus->dispatch(
                    new SaveRecurringOrder(
                        $loggedUser->id,
                        (int) $day,
                        $items,
                    ),
                );
            }

            if (!empty($extraItems)) {
                $this->bus->dispatch(
                    new SaveRecurringOrderExtras(
                        $loggedUser->id,
                        (int) $day,
                        $extraItems,
                    ),
                );
            }

            $this->addFlash('success', 'Uložili jsme vaši pravidelnou objednávku.');

            return $this->redirectToRoute('user_recurring_order', ['day' => $day]);
        }

        $allowedDays = [];
        $postalCode = $loggedUser->deliveryZip ?? '';

        if ($place->allowOnlyWholesale === true) {
            $allowedDays = $this->wholesaleDelivery->getAllowedDaysForWholesalePlace($place);
        }

        if ($placeId === CeskaKrutaDelivery::DELIVERY_PLACE_ID) {
            $allowedDays = $this->ceskaKrutaDelivery->getAllowedDaysForPostalCode($postalCode);
        }

        if ($placeId === CoolBalikDelivery::DELIVERY_PLACE_ID) {
            try {
                $allowedDays = $this->coolBalikDelivery->getAllowedDaysForPostalCode($postalCode);
            } catch (CoolBalikUnavailable) {
                // Existing orders can be opened and changed, only a new day can not be offered
                $this->addFlash('warning', CoolBalikUnavailable::MESSAGE_FOR_CUSTOMER);
            }
        }

        $nextDeadline = null;
        $nextOrderingDay = null;
        $productsForExtras = [];

        if ($day !== null && $isDayDelivered) {
            $nextDeadline = $this->orderingDeadline->nextDeadline((int) $day, $placeId);
            $nextOrderingDay = $this->orderingDeadline->nextOrderDay((int) $day, $placeId);

            // Get products for extra items - allow all products, but check turkey availability
            $week = new Week((int) $nextOrderingDay->format('W'), (int) $nextOrderingDay->format('Y'));
            $allProducts = $this->getProducts->all($week);

            $productsForExtras = array_filter($allProducts, function(Product $product): bool {
                // Allow all products, but for turkeys check if they have weight (are available)
                return !$product->isTurkey || $product->weightFrom !== null;
            });
            $productsForExtras = array_filter($productsForExtras, static fn(Product $product): bool => !in_array($product->id, $bannedProductIds, true));
        }

        return $this->render('user_recurring_order.html.twig', [
            'products' => $products,
            'products_for_extras' => $productsForExtras,
            'day' => $day,
            'orders_by_day' => $ordersByDay,
            'active_skips' => $activeSkips,
            'allowed_days' => array_filter($allowedDays, $place->deliversOn(...)),
            'is_day_delivered' => $isDayDelivered,
            'days_without_delivery' => $this->recurringOrderDays->withoutDelivery($loggedUser->id),
            'next_deadline' => $nextDeadline,
            'next_ordering_day' => $nextOrderingDay,
            'days_short' => [
                1 => 'Po',
                2 => 'Út',
                3 => 'St',
                4 => 'Čt',
                5 => 'Pá',
                6 => 'So',
                7 => 'Ne',
            ],
            'days' => [
                1 => 'Pondělí',
                2 => 'Úterý',
                3 => 'Středa',
                4 => 'Čtvrtek',
                5 => 'Pátek',
                6 => 'Sobota',
                7 => 'Neděle',
            ],
        ]);
    }
}
