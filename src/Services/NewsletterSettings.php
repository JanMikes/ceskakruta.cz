<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Services;

use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

readonly final class NewsletterSettings
{
    public function __construct(
        #[Autowire(env: 'bool:NEWSLETTER_ENABLED')]
        public bool $enabled,
        #[Autowire(env: 'NEWSLETTER_ARTICLES_SINCE')]
        private string $articlesSince,
    ) {
    }

    /**
     * Only articles published since this day are sent, null = not set or not a date.
     */
    public function articlesSince(): null|DateTimeImmutable
    {
        $since = DateTimeImmutable::createFromFormat('!Y-m-d', $this->articlesSince);

        return $since !== false && $since->format('Y-m-d') === $this->articlesSince ? $since : null;
    }

    /**
     * Would an article published now be sent?
     */
    public function sendsNewArticles(): bool
    {
        $since = $this->articlesSince();

        return $this->enabled && $since !== null && $since <= new DateTimeImmutable();
    }
}
