<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Services;

use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Limits of forms that send an e-mail, add rows or ask another service. The numbers are in config/packages/rate_limiter_shop.php.
 */
readonly final class FormLimits
{
    public function __construct(
        #[AutowireLocator('rate_limiter', indexAttribute: 'name')]
        private ContainerInterface $limiters,
        private RequestStack $requestStack,
        private Security $security,
    ) {
    }

    /**
     * Counts one sent form. Trying again does not prolong the waiting.
     *
     * @param 'order'|'registration'|'newsletter'|'ares' $form
     *
     * @return null|string message for the customer when there were too many of them, null = go on
     */
    public function refusal(string $form, string $email): null|string
    {
        // The staff enters orders for customers
        if ($this->security->isGranted('ROLE_ADMIN')) {
            return null;
        }

        // One customer has a whole /64 network of IPv6 addresses
        $address = IpUtils::anonymize($this->requestStack->getMainRequest()?->getClientIp() ?? '', 0, 8);

        foreach ([$form . '_address' => $address, $form . '_email' => mb_strtolower($email)] as $name => $key) {
            $factory = $this->limiters->get($name);
            assert($factory instanceof RateLimiterFactoryInterface);
            $limit = $factory->create($key)->consume();

            if (!$limit->isAccepted()) {
                $minutes = max(1, (int) ceil(($limit->getRetryAfter()->getTimestamp() - time()) / 60));

                return sprintf('Formulář byl odeslán příliš mnohokrát. Zkuste to prosím znovu za %d min, nebo nám zavolejte na +420 596 546 672.', $minutes);
            }
        }

        return null;
    }
}
