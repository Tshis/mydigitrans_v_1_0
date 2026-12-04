<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Agency;
use App\Entity\Branch;
use App\Entity\Bus;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\ActiveStatus;
use App\Enum\BranchStatus;
use App\Enum\SubscriptionStatus;
use App\Enum\UserType;
use Doctrine\ORM\EntityManagerInterface;

final class AgencyQuotaGuard
{
    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {}

    /**
     * Vérifie si l'agence peut ajouter une nouvelle succursale selon son abonnement actif.
     *
     * @throws \DomainException
     */
    public function assertCanCreateBranch(Agency $agency): void
    {
        $sub = $this->getActiveSubscriptionOrThrow($agency);
        $max = $sub->getPlan()?->getMaxBranches();
        if (null === $max) {
            return;
        }

        $current = (int) $this->em->createQueryBuilder()
            ->select('COUNT(b.id)')
            ->from(Branch::class, 'b')
            ->andWhere('b.agency = :agency')
            ->andWhere('b.status = :opened')
            ->setParameter('agency', $agency)
            ->setParameter('opened', BranchStatus::Opened)
            ->getQuery()
            ->getSingleScalarResult();

        if ($current >= $max) {
            throw new \DomainException(sprintf(
                'Quota atteint : votre forfait [%s] autorise au maximum %d succursale(s) active(s) (%d/%d utilisées). Passez à un forfait supérieur pour en ajouter davantage.',
                $sub->getPlan()?->getName(),
                $max,
                $current,
                $max
            ));
        }
    }

    /**
     * Vérifie si l'agence peut ajouter un nouvel agent/utilisateur selon son abonnement actif.
     *
     * @throws \DomainException
     */
    public function assertCanCreateUser(Agency $agency): void
    {
        $sub = $this->getActiveSubscriptionOrThrow($agency);
        $max = $sub->getPlan()?->getMaxUsers();
        if (null === $max) {
            return;
        }

        $current = (int) $this->em->createQueryBuilder()
            ->select('COUNT(u.id)')
            ->from(User::class, 'u')
            ->andWhere('u.agency = :agency')
            ->andWhere('u.userType = :agencyType')
            ->andWhere('u.isActive = :active')
            ->setParameter('agency', $agency)
            ->setParameter('agencyType', UserType::Agency)
            ->setParameter('active', true)
            ->getQuery()
            ->getSingleScalarResult();

        if ($current >= $max) {
            throw new \DomainException(sprintf(
                'Quota atteint : votre forfait [%s] autorise au maximum %d utilisateur(s) actif(s) (%d/%d utilisés). Passez à un forfait supérieur pour recruter davantage.',
                $sub->getPlan()?->getName(),
                $max,
                $current,
                $max
            ));
        }
    }

    /**
     * Vérifie si l'agence peut ajouter un nouveau véhicule/bus selon son abonnement actif.
     *
     * @throws \DomainException
     */
    public function assertCanCreateBus(Agency $agency): void
    {
        $sub = $this->getActiveSubscriptionOrThrow($agency);
        $max = $sub->getPlan()?->getMaxBuses();
        if (null === $max) {
            return;
        }

        $current = (int) $this->em->createQueryBuilder()
            ->select('COUNT(bus.id)')
            ->from(Bus::class, 'bus')
            ->andWhere('bus.agency = :agency')
            ->andWhere('bus.status = :active')
            ->setParameter('agency', $agency)
            ->setParameter('active', ActiveStatus::Active)
            ->getQuery()
            ->getSingleScalarResult();

        if ($current >= $max) {
            throw new \DomainException(sprintf(
                'Quota atteint : votre forfait [%s] autorise au maximum %d véhicule(s) actif(s) (%d/%d utilisés). Passez à un forfait supérieur pour agrandir votre flotte.',
                $sub->getPlan()?->getName(),
                $max,
                $current,
                $max
            ));
        }
    }

    private function getActiveSubscriptionOrThrow(Agency $agency): Subscription
    {
        $now = new \DateTimeImmutable();

        $sub = $this->em->createQueryBuilder()
            ->select('s', 'p')
            ->from(Subscription::class, 's')
            ->join('s.plan', 'p')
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

        if (!$sub instanceof Subscription) {
            throw new \DomainException('Aucun abonnement actif valide trouvé pour votre agence.');
        }

        return $sub;
    }


    public function hasActiveSubscription(Agency $agency): bool
    {
        $now = new \DateTimeImmutable();

        $sub = $this->em->createQueryBuilder()
            ->select('s.id')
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

        return null !== $sub;
    }
}
