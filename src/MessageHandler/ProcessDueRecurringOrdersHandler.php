<?php

declare(strict_types=1);

namespace CeskaKruta\Web\MessageHandler;

use CeskaKruta\Web\Message\CreateOrderFromRecurringOrder;
use CeskaKruta\Web\Message\ProcessDueRecurringOrders;
use CeskaKruta\Web\Query\GetPlaces;
use CeskaKruta\Web\Query\GetRecurringOrderCandidates;
use CeskaKruta\Web\Repository\RecurringOrderSkipRepository;
use CeskaKruta\Web\Services\AdvisoryLock;
use CeskaKruta\Web\Services\OrderingDeadline;
use CeskaKruta\Web\Value\RecurringOrder\RecurringOrderCandidate;
use CeskaKruta\Web\Value\RecurringOrder\RecurringOrderProblem;
use CeskaKruta\Web\Value\RecurringOrder\RecurringOrdersRun;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\DelayedMessageHandlingException;
use Symfony\Component\Messenger\Exception\WrappedExceptionsInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Exception\RfcComplianceException;

/**
 * Every order is created by its own message on the command bus, i.e. in its own transaction. This handler must therefore not
 * run on the command bus, its transaction would join them into one.
 *
 * Logs contain only ids and the class of an exception: messages of SMTP and database errors quote personal data.
 */
#[AsMessageHandler(bus: 'batch_bus')]
readonly final class ProcessDueRecurringOrdersHandler
{
    private const LOCK = 'recurring-orders';
    private const MAX_CREATED = 5;

    // The cron runs every 2 minutes, the same problem goes to Sentry only once per this time
    private const REPORT_PROBLEM_AFTER = 'P7D';
    private const REPORT_FAILURE_AFTER = 'PT1H';

    public function __construct(
        private MessageBusInterface $messageBus,
        private GetRecurringOrderCandidates $getRecurringOrderCandidates,
        private RecurringOrderSkipRepository $recurringOrderSkipRepository,
        private GetPlaces $getPlaces,
        private OrderingDeadline $orderingDeadline,
        private AdvisoryLock $lock,
        private ManagerRegistry $managerRegistry,
        private CacheItemPoolInterface $cache,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(ProcessDueRecurringOrders $message): RecurringOrdersRun
    {
        if (!$this->lock->acquire(self::LOCK)) {
            return new RecurringOrdersRun(anotherRunInProgress: true);
        }

        try {
            return $this->process();
        } finally {
            $this->lock->release(self::LOCK);
        }
    }

    private function process(): RecurringOrdersRun
    {
        $activeSkips = $this->recurringOrderSkipRepository->getActiveSkipsByUserAndDay();
        $created = $createdWithoutMail = $failed = $skipped = [];

        foreach ($this->getRecurringOrderCandidates->all() as $order) {
            // Only created orders count, the others must not take the places of those behind them
            if (count($created) >= self::MAX_CREATED) {
                break;
            }

            if (isset($activeSkips[$order->userId . '_' . $order->dayOfWeek])) {
                continue;
            }

            try {
                $problem = $this->problemOfCustomer($order);

                // Without a customer, a place and its delivery day there is no deadline
                if ($problem === null && !$this->isDue($order)) {
                    continue;
                }

                $problem ??= $this->problemOfDelivery($order);

                if ($problem !== null) {
                    $skipped[$order->id] = $problem;
                    $this->report(LogLevel::WARNING, 'Recurring order skipped: ' . $problem->value, $order, self::REPORT_PROBLEM_AFTER);

                    continue;
                }

                $this->messageBus->dispatch(new CreateOrderFromRecurringOrder(Uuid::fromString($order->id)));
                $created[] = $order->id;
            } catch (DelayedMessageHandlingException $exception) {
                // Committed, only the mails are sent later. There is no second attempt, it would create another order.
                $created[] = $createdWithoutMail[] = $order->id;
                $this->report(LogLevel::ERROR, 'Recurring order created, but its e-mail was not sent', $order, self::REPORT_FAILURE_AFTER, $exception);
            } catch (\Throwable $exception) {
                $failed[] = $order->id;
                $this->report(LogLevel::ERROR, 'Recurring order failed', $order, self::REPORT_FAILURE_AFTER, $exception);
            } finally {
                $this->forgetEntities();
            }
        }

        return new RecurringOrdersRun($created, $createdWithoutMail, $failed, $skipped);
    }

    private function problemOfCustomer(RecurringOrderCandidate $order): null|RecurringOrderProblem
    {
        if ($order->email === null) {
            return RecurringOrderProblem::CustomerInactive;
        }

        $place = $this->getPlaces->all()[$order->preferredPlaceId ?? 0] ?? null;

        if ($place === null) {
            return RecurringOrderProblem::NoPlace;
        }

        if (!$place->deliversOn($order->dayOfWeek)) {
            return RecurringOrderProblem::DayWithoutDelivery;
        }

        return null;
    }

    private function problemOfDelivery(RecurringOrderCandidate $order): null|RecurringOrderProblem
    {
        if (!$order->hasDeliveryAddress) {
            return RecurringOrderProblem::NoDeliveryAddress;
        }

        try {
            new Address((string) $order->email);
        } catch (RfcComplianceException) {
            return RecurringOrderProblem::InvalidEmail;
        }

        return null;
    }

    /**
     * Due = in the 24 hours after the deadline and not ordered since the deadline.
     */
    private function isDue(RecurringOrderCandidate $order): bool
    {
        assert($order->preferredPlaceId !== null);

        $now = $this->clock->now();
        $deadline = $this->orderingDeadline->deadlineForCurrentPeriod($order->dayOfWeek, $order->preferredPlaceId);

        return $now > $deadline
            && $now < $deadline->modify('+24 hours')
            && ($order->lastOrderedAt === null || $order->lastOrderedAt < $deadline);
    }

    /**
     * Changes of a failed order stay in the entity manager and the next order would save them. An error in a flush closes it.
     */
    private function forgetEntities(): void
    {
        $entityManager = $this->managerRegistry->getManager();
        assert($entityManager instanceof EntityManagerInterface);

        if ($entityManager->isOpen()) {
            $entityManager->clear();
        } else {
            $this->managerRegistry->resetManager();
        }
    }

    /**
     * Warnings and errors go to Sentry (config/packages/sentry.php), a repeated report is only an info.
     */
    private function report(string $level, string $message, RecurringOrderCandidate $order, string $repeatAfter, null|\Throwable $exception = null): void
    {
        $context = ['recurring_order_id' => $order->id, 'user_id' => $order->userId];

        if ($exception !== null) {
            if ($exception instanceof WrappedExceptionsInterface) {
                $exception = array_values($exception->getWrappedExceptions(recursive: true))[0] ?? $exception;
            }

            $message .= ': ' . $exception::class;
            $context['thrown_at'] = $exception->getFile() . ':' . $exception->getLine();
            $context['trace'] = array_map(
                static fn (array $frame): string => ($frame['file'] ?? '') . ':' . ($frame['line'] ?? ''),
                array_slice($exception->getTrace(), 0, 15),
            );
        }

        $reported = $this->cache->getItem('recurring_order_report.' . hash('xxh128', $order->id . $message));

        if ($reported->isHit()) {
            $level = LogLevel::INFO;
        } else {
            $this->cache->save($reported->set(true)->expiresAfter(new \DateInterval($repeatAfter)));
        }

        $this->logger->log($level, $message, $context);
    }
}
