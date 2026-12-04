<?php

declare(strict_types=1);

namespace App\Controller\web\admin\agency;

use App\Controller\web\admin\AbstractAdminController;
use App\Entity\Subscription;
use App\Enum\Scope;
use App\Enum\SubscriptionStatus;
use App\Service\SubscriptionPlanCatalog;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class SubscriptionExpiredController extends AbstractAdminController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SubscriptionPlanCatalog $planCatalog,
    ) {}

    protected function scope(): Scope
    {
        return Scope::Agency;
    }

    #[Route('/admin/agency/subscription/expired', name: 'admin_agency_subscription_expired', methods: ['GET'])]
    public function expired(): Response
    {
        $actor = $this->actor();
        $agency = $actor->getAgency();
        $now = new \DateTimeImmutable();

        // Si un abonnement actif valide existe finalement, on renvoie l'utilisateur vers son tableau de bord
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
            return $this->redirectToRoute('admin_agency_dashboard');
        }

        // Récupérer le dernier abonnement enregistré (expiré, suspendu ou annulé) pour information
        /** @var Subscription|null $lastSubscription */
        $lastSubscription = $this->em->createQueryBuilder()
            ->select('s', 'p', 'c')
            ->from(Subscription::class, 's')
            ->join('s.plan', 'p')
            ->join('p.currency', 'c')
            ->andWhere('s.agency = :agency')
            ->setParameter('agency', $agency)
            ->orderBy('s.endAt', 'DESC')
            ->addOrderBy('s.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $this->render('admin/agency/subscription/expired.html.twig', [
            'page'              => 'subscription_expired',
            'agency'            => $agency,
            'last_subscription' => $lastSubscription,
            'plans'             => $this->planCatalog->activePlans(),
            'is_agency_admin'   => \in_array('ROLE_AGENCY_ADMIN', $actor->getRoles(), true),
        ]);
    }
}
