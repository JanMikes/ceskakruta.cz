<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Message;

/**
 * One batch, continues after the account `afterId`. Returns WrappedPasswordsBatch.
 */
readonly final class WrapMd5Passwords
{
    public function __construct(
        public int $afterId = 0,
        public int $limit = 20,
    ) {
    }
}
