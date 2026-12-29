<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Value\RecurringOrder;

/**
 * Result of ProcessDueRecurringOrders, everywhere ids of the recurring orders.
 */
readonly final class RecurringOrdersRun
{
    /**
     * @param list<string> $created incl. those of `$createdWithoutMail`
     * @param list<string> $createdWithoutMail the order exists, but sending of a mail about it failed
     * @param list<string> $failed unexpected error, nothing was created, the next run tries again
     * @param array<string, RecurringOrderProblem> $skipped
     */
    public function __construct(
        public array $created = [],
        public array $createdWithoutMail = [],
        public array $failed = [],
        public array $skipped = [],
        public bool $anotherRunInProgress = false,
    ) {
    }

    public function isSuccessful(): bool
    {
        return $this->failed === [] && $this->createdWithoutMail === [];
    }
}
