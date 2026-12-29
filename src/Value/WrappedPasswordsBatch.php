<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Value;

readonly final class WrappedPasswordsBatch
{
    public function __construct(
        public int $wrapped,
        // Changed by their owners while the batch was running, left as they are
        public int $changedMeanwhile,
        // null = there was nothing more to do
        public null|int $lastId,
    ) {
    }
}
