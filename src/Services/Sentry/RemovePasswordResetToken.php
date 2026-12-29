<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Services\Sentry;

use Sentry\Breadcrumb;
use Sentry\Event;

/**
 * Replaces the token in every address of the page for a new password (request, referrer, breadcrumbs, spans, messages, arguments).
 */
final class RemovePasswordResetToken
{
    public function __invoke(Event $event): Event
    {
        $event->setRequest($this->cleanArray($event->getRequest()));
        $event->setExtra($this->cleanArray($event->getExtra()));
        $event->setTags(array_map($this->cleanString(...), $event->getTags()));
        $event->setBreadcrumb(array_map($this->cleanBreadcrumb(...), $event->getBreadcrumbs()));

        if ($event->getTransaction() !== null) {
            $event->setTransaction($this->cleanString($event->getTransaction()));
        }

        foreach ($event->getContexts() as $name => $context) {
            $event->setContext($name, $this->cleanArray($context));
        }

        if ($event->getMessage() !== null) {
            $formatted = $event->getMessageFormatted();
            $event->setMessage(
                $this->cleanString($event->getMessage()),
                array_map($this->cleanString(...), $event->getMessageParams()),
                $formatted === null ? null : $this->cleanString($formatted),
            );
        }

        foreach ($event->getExceptions() as $exception) {
            $exception->setValue($this->cleanString($exception->getValue()));

            foreach ($exception->getStacktrace()?->getFrames() ?? [] as $frame) {
                $frame->setVars($this->cleanArray($frame->getVars()));
            }
        }

        foreach ($event->getSpans() as $span) {
            $span->setTags(array_map($this->cleanString(...), $span->getTags()));
            if ($span->getDescription() !== null) {
                $span->setDescription($this->cleanString($span->getDescription()));
            }

            $span->setData($this->cleanArray($span->getData()));
        }

        return $event;
    }

    private function cleanBreadcrumb(Breadcrumb $breadcrumb): Breadcrumb
    {
        if ($breadcrumb->getMessage() !== null) {
            $breadcrumb = $breadcrumb->withMessage($this->cleanString($breadcrumb->getMessage()));
        }

        foreach ($this->cleanArray($breadcrumb->getMetadata()) as $name => $value) {
            $breadcrumb = $breadcrumb->withMetadata((string) $name, $value);
        }

        return $breadcrumb;
    }

    /**
     * @template TKey of array-key
     *
     * @param array<TKey, mixed> $values
     *
     * @return array<TKey, mixed>
     */
    private function cleanArray(array $values): array
    {
        return array_map($this->clean(...), $values);
    }

    private function clean(mixed $value): mixed
    {
        return match (true) {
            is_string($value) => $this->cleanString($value),
            is_array($value) => $this->cleanArray($value),
            default => $value,
        };
    }

    private function cleanString(string $value): string
    {
        return (string) preg_replace('~(/obnoveni-hesla/)[^/?#&\s"\'<>]+~i', '$1[token]', $value);
    }
}
