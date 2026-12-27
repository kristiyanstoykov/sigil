<?php

declare(strict_types=1);

namespace App\Certificate\EventSubscriber;

use App\Certificate\Repository\CertificateRepository;
use App\Core\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The certificate gate: without a usable certificate a user can only reach
 * the dashboard, the document pages (uploading/storing/viewing needs no signing
 * key - only signing does), the signature-request pages (asking someone else to
 * sign needs no key either), the delivery pages (nobody signs anything in a
 * delivery), the receipt pages, the notification inbox, the data export, and
 * the certificate pages. Everything else
 * redirects to the wizard. Mirrors TwoFactorEnrollmentSubscriber, which runs
 * first - this gate stays silent until 2FA enrollment is complete.
 */
final class CertificateEnrollmentSubscriber implements EventSubscriberInterface
{
    /** Routes (or route prefixes via app_certificate*) reachable without a certificate. */
    private const ALLOWED_ROUTES = [
        'app_dashboard',    // includes the inbox tab - deliveries can be received
        'app_logout',
        'app_2fa_setup',    // 2FA management stays reachable
        'app_2fa_disable',
        'app_home',         // the public site
        'app_privacy',
        'app_terms',
    ];

    public function __construct(
        private readonly Security $security,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly CertificateRepository $certificates,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => 'onKernelRequest'];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return; // anonymous - firewall/login handles it
        }

        // still inside the 2FA enrollment or code-entry flow - let those gates win
        if (!$user->isGoogleAuthenticatorEnabled()
            || !$this->security->isGranted('IS_AUTHENTICATED_FULLY')) {
            return;
        }

        $route = (string) $event->getRequest()->attributes->get('_route');
        if (\in_array($route, self::ALLOWED_ROUTES, true)
            || str_starts_with($route, 'app_certificate')
            // A revocation list is public data for verifiers (ADR-016).
            || 'app_crl' === $route
            || str_starts_with($route, 'app_document')
            // Asking other people to sign is not signing: the requester needs no
            // key of their own, only the people on the list do.
            || str_starts_with($route, 'app_signing_request')
            // Delivering involves no signature at all, on either side - a
            // recipient is served, never asked.
            || str_starts_with($route, 'app_delivery')
            // Same reasoning for the receipt that request produced - it is
            // evidence about a delivery, not a signing operation.
            || str_starts_with($route, 'app_receipt')
            // The inbox is how a delivery reaches someone, and a recipient needs
            // no certificate to be served. Gating it would hide the notice
            // behind a wizard for a key they never have to have.
            || str_starts_with($route, 'app_notification')
            // Reading one's own record needs no key either.
            || str_starts_with($route, 'app_audit_log')
            // Administering who may register involves no signature.
            || str_starts_with($route, 'app_admin')
            // Taking one's data out (ADR-015) - a recipient with no key has data too.
            || str_starts_with($route, 'app_account')
            || str_starts_with($route, 'app_temp_download')) {
            return;
        }

        if ($this->certificates->userHasUsableCertificate($user)) {
            return;
        }

        $event->setResponse(
            new RedirectResponse($this->urlGenerator->generate('app_certificate_new')),
        );
    }
}
