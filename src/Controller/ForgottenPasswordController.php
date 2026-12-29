<?php
declare(strict_types=1);

namespace CeskaKruta\Web\Controller;

use CeskaKruta\Web\Exceptions\UserNotRegistered;
use CeskaKruta\Web\FormData\RequestPasswordResetFormData;
use CeskaKruta\Web\FormType\RequestPasswordResetFormType;
use CeskaKruta\Web\Message\RequestPasswordReset;
use CeskaKruta\Web\Value\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ForgottenPasswordController extends AbstractController
{
    public function __construct(
        readonly private MessageBusInterface $bus,
        readonly private TranslatorInterface $translator,
        #[Autowire(service: 'limiter.password_reset_email')]
        readonly private RateLimiterFactoryInterface $emailLimiter,
        #[Autowire(service: 'limiter.password_reset_address')]
        readonly private RateLimiterFactoryInterface $addressLimiter,
    ) {}

    #[Route(path: '/zapomenute-heslo', name: 'forgotten_password')]
    public function __invoke(#[CurrentUser] null|User $user, Request $request): Response
    {
        if ($user !== null) {
            return $this->redirectToRoute('user_my_account');
        }

        $formData = new RequestPasswordResetFormData();
        $form = $this->createForm(RequestPasswordResetFormType::class, $formData);

        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $minutes = $this->minutesToWait($formData->email, $request);
            if ($minutes !== null) {
                $form->addError(new FormError($this->translator->trans(
                    'Příliš mnoho žádostí o obnovení hesla, zkuste to prosím znovu za %count% minutu.|Příliš mnoho žádostí o obnovení hesla, zkuste to prosím znovu za %count% minuty.|Příliš mnoho žádostí o obnovení hesla, zkuste to prosím znovu za %count% minut.',
                    ['%count%' => $minutes],
                )));

                return $this->render('forgotten_password.html.twig', ['form' => $form], new Response(status: Response::HTTP_TOO_MANY_REQUESTS));
            }

            try {
                $this->bus->dispatch(
                    new RequestPasswordReset($formData->email),
                );
            } catch (HandlerFailedException $failedException) {
                $realException = $failedException->getPrevious();

                // The answer does not depend on it
                if (!$realException instanceof UserNotRegistered) {
                    throw $realException ?? $failedException;
                }
            }

            $this->addFlash('success', 'Pokud je tento e-mail u nás zaregistrován, poslali jsme na něj odkaz pro nastavení nového hesla. Pokud vám zpráva nedorazí, zkontrolujte pro jistotu složku SPAM.');

            return $this->redirectToRoute('homepage');
        }

        return $this->render('forgotten_password.html.twig', [
            'form' => $form,
        ]);
    }

    /**
     * @return null|int null = the request is within the limits, they count also addresses without an account
     */
    private function minutesToWait(string $email, Request $request): null|int
    {
        foreach ([
            // One network of IPv6 (/64) = one address of IPv4
            $this->addressLimiter->create(IpUtils::anonymize((string) $request->getClientIp(), 0, 8)),
            $this->emailLimiter->create(mb_strtolower($email)),
        ] as $limiter) {
            $limit = $limiter->consume();
            if (!$limit->isAccepted()) {
                // The time is rounded up to the whole second
                return max(1, (int) ceil(($limit->getRetryAfter()->getTimestamp() - time() - 1) / 60));
            }
        }

        return null;
    }
}
