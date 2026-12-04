<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\Agency;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\SubscriptionStatus;
use App\Enum\UserType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class AgencySubscriptionGuardSubscriber implements EventSubscriberInterface
{
    private const ALLOWED_ROUTES = [
        'admin_agency_subscription_expired',
        'security_login_logout',
        'security_login_logout_check',
        'security_login_index',
    ];

    public function __construct(
        private readonly Security $security,
        private readonly EntityManagerInterface $em,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onKernelRequest', -5],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $path = $request->getPathInfo();

        if (!str_starts_with($path, '/admin/agency')) {
            return;
        }

        $route = (string) $request->attributes->get('_route', '');
        if (\in_array($route, self::ALLOWED_ROUTES, true)) {
            return;
        }

        $user = $this->security->getUser();
        if (!$user instanceof User || UserType::Agency !== $user->getUserType()) {
            return;
        }

        $agency = $user->getAgency();
        if (!$agency instanceof Agency) {
            return;
        }

        if (!$this->hasValidActiveSubscription($agency)) {
            $event->setResponse(new RedirectResponse(
                $this->urlGenerator->generate('admin_agency_subscription_expired')
            ));
        }
    }

    private function hasValidActiveSubscription(Agency $agency): bool
    {
        $now = new \DateTimeImmutable();

        $activeSub = $this->em->createQueryBuilder()
            ->select('s')
            ->from(Subscription::class, 's')
            ->andWhere('s.agency = :agency')
            ->andWhere('s.status = :active')
            ->andWhere('s.startAt <= :now')
            ->andWhere('s.endAt > :now')
            ->setParameter('agency', $agency)
            ->setParameter('active', SubscriptionStatus::Active)
            ->setParameter('now', $now)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        if ($activeSub instanceof Subscription) {
            return true;
        }

        // Marque automatiquement comme Expired tout abonnement actif dont endAt est dépassé
        /** @var list<Subscription> $staleSubs */
        $staleSubs = $this->em->createQueryBuilder()
            ->select('s')
            ->from(Subscription::class, 's')
            ->andWhere('s.agency = :agency')
            ->andWhere('s.status = :active')
            ->andWhere('s.endAt <= :now')
            ->setParameter('agency', $agency)
            ->setParameter('active', SubscriptionStatus::Active)
            ->setParameter('now', $now)
            ->getQuery()
            ->getResult();

        if ([] !== $staleSubs) {
            foreach ($staleSubs as $stale) {
                $stale->setStatus(SubscriptionStatus::Expired);
            }
            $this->em->flush();
        }

        return false;
    }
}
