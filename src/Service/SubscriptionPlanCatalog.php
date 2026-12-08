<?php

declare(strict_types=1);

namespace App\Service;


use App\Entity\PlanFeature;
use App\Entity\Subscription;
use App\Entity\SubscriptionPlan;
use App\Enum\ActiveStatus;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Plans d'abonnement actifs, prêts pour la page « Sélectionnez votre Plan d'Abonnement ».
 */
final class SubscriptionPlanCatalog
{
    private const UNLIMITED = 'Illimité';

    public function __construct(private readonly EntityManagerInterface $em) {}

    /**
     * @return list<array{
     *     id: int,
     *     level: string,
     *     name: string,
     *     price: string,
     *     currency: string,
     *     duration_days: int,
     *     max_branches: int|string,
     *     max_buses: int|string,
     *     max_users: int|string,
     *     has_promo: bool,
     *     promo_trial_days: ?int,
     *     promo_ends_at: ?\DateTimeImmutable,
     *     features: array<string, string>
     * }>
     */
    public function activePlans(): array
    {
        $now = new \DateTimeImmutable();

        /** @var list<SubscriptionPlan> $plans */
        $plans = $this->em->createQueryBuilder()
            ->select('p', 'c')
            ->from(SubscriptionPlan::class, 'p')
            ->join('p.currency', 'c')
            ->andWhere('p.status = :active')
            ->setParameter('active', ActiveStatus::Active->value)
            ->orderBy('p.price', 'ASC')
            ->getQuery()
            ->getResult();

        if ([] === $plans) {
            return [];
        }

        /** @var list<PlanFeature> $links */
        $links = $this->em->createQueryBuilder()
            ->select('pf', 'f')
            ->from(PlanFeature::class, 'pf')
            ->join('pf.feature', 'f')
            ->andWhere('IDENTITY(pf.plan) IN (:plans)')
            ->andWhere('f.status = :active')
            ->setParameter('plans', array_map(static fn(SubscriptionPlan $p): int => (int) $p->getId(), $plans))
            ->setParameter('active', ActiveStatus::Active->value)
            ->orderBy('f.name', 'ASC')
            ->getQuery()
            ->getResult();

        $features = [];
        foreach ($links as $link) {
            $feature = $link->getFeature();
            $features[(int) $link->getPlan()?->getId()][(string) $feature?->getCode()] = (string) $feature?->getName();
        }

        $out = [];
        foreach ($plans as $plan) {
            $days = (int) $plan->getDurationDays();
            $hasPromo = $plan->hasActiveLaunchPromo($now);

            $out[] = [
                'id'               => (int) $plan->getId(),
                'level'            => $hasPromo ? 'Offre de lancement' : match (true) {
                    $days <= 15 => 'Essai',
                    $days <= 31 => 'Mensuel',
                    $days >= 360 => 'Annuel',
                    default => 'Périodique',
                },
                'name'             => (string) $plan->getName(),
                'price'            => (string) $plan->getPrice(),
                'currency'         => (string) $plan->getCurrency()?->getCode(),
                'duration_days'    => $days,
                'max_branches'     => $plan->getMaxBranches() ?? self::UNLIMITED,
                'max_buses'        => $plan->getMaxBuses() ?? self::UNLIMITED,
                'max_users'        => $plan->getMaxUsers() ?? self::UNLIMITED,
                'has_promo'        => $hasPromo,
                'promo_trial_days' => $hasPromo ? $plan->getPromoTrialDays() : null,
                'promo_ends_at'    => $hasPromo ? $plan->getPromoEndsAt() : null,
                'features'         => $features[(int) $plan->getId()] ?? [],
            ];
        }

        return $out;
    }

    /**
     * Calcule les informations du bandeau d'abonnement côté agence en cumulant
     * tous les blocs de souscriptions actives consécutifs payés d'avance (Mois 1, 2, 3...).
     *
     * @return array{planName: string, daysRemaining: int, endAt: \DateTimeImmutable, isExpiringSoon: bool}|null
     */
    public function activeSubscriptionBanner(\App\Entity\Agency $agency): ?array
    {
        $now = new \DateTimeImmutable();

        /** @var list<\App\Entity\Subscription> $activeSubs */
        $activeSubs = $this->em->createQueryBuilder()
            ->select('s', 'p')
            ->from(\App\Entity\Subscription::class, 's')
            ->join('s.plan', 'p')
            ->andWhere('s.agency = :agency')
            ->andWhere('s.status = :active')
            ->andWhere('s.endAt > :now')
            ->setParameter('agency', $agency)
            ->setParameter('active', \App\Enum\SubscriptionStatus::Active)
            ->setParameter('now', $now)
            ->orderBy('s.startAt', 'ASC')
            ->addOrderBy('s.endAt', 'ASC')
            ->getQuery()
            ->getResult();

        if ([] === $activeSubs) {
            return null;
        }

        $currentSub = $activeSubs[0];
        $cumulativeEndAt = $currentSub->getEndAt();

        // Chaînage de tous les blocs consécutifs payés d'avance
        foreach ($activeSubs as $sub) {
            $subStart = $sub->getStartAt();
            $subEnd = $sub->getEndAt();
            if (null === $subStart || null === $subEnd || null === $cumulativeEndAt) {
                continue;
            }
            // Si ce bloc commence au plus tard à l'expiration du bloc précédent (avec 1 jour de tolérance), on étend l'échéance cumulée
            if ($subStart <= $cumulativeEndAt->modify('+1 day') && $subEnd > $cumulativeEndAt) {
                $cumulativeEndAt = $subEnd;
            }
        }

        if (null === $cumulativeEndAt) {
            return null;
        }

        $secondsRemaining = max(0, $cumulativeEndAt->getTimestamp() - $now->getTimestamp());
        $daysRemaining = (int) ceil($secondsRemaining / 86400);

        return [
            'planName'       => (string) ($currentSub->getPlan()?->getName() ?? 'Standard'),
            'daysRemaining'  => $daysRemaining,
            'endAt'          => $cumulativeEndAt,
            'isExpiringSoon' => $daysRemaining <= 7,
        ];
    }


    /**
     * Verifie si la promotion lancée par rapport à un plan est valable à la souscription ou au renouvellement
     */
    public function isLaunchPromoAvailable(SubscriptionPlan $plan, ?\DateTimeImmutable $at = null): bool
    {
        $at ??= new \DateTimeImmutable();
        if (!$plan->hasActiveLaunchPromo($at)) {
            return false;
        }

        $maxAgencies = $plan->getPromoMaxAgencies();
        if (null === $maxAgencies) {
            return true;
        }

        $qb = $this->em->createQueryBuilder()
            ->select('COUNT(DISTINCT IDENTITY(s.agency))')
            ->from(Subscription::class, 's')
            ->andWhere('s.plan = :plan')
            ->setParameter('plan', $plan);

        if (null !== $plan->getPromoStartsAt()) {
            $qb->andWhere('s.createdAt >= :start')->setParameter('start', $plan->getPromoStartsAt());
        }

        $beneficiariesCount = (int) $qb->getQuery()->getSingleScalarResult();

        return $beneficiariesCount < $maxAgencies;
    }
}
