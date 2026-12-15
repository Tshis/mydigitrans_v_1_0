<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Agency;
use App\Entity\Invoice;
use App\Entity\Subscription;
use App\Entity\SubscriptionPlan;
use App\Entity\SubscriptionPayment;
use App\Entity\User;
use App\Enum\ActiveStatus;
use App\Enum\InvoiceStatus;
use App\Enum\InvoiceType;
use App\Enum\SubscriptionStatus;
use Doctrine\ORM\EntityManagerInterface;

final class PlatformSubscriptionService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ReferenceGenerator $referenceGenerator,
        private readonly PlatformCommissionService $commissionService,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function getOverview(array $filters = []): array
    {
        $now = new \DateTimeImmutable();
        $inSevenDays = $now->modify('+7 days');
        $monthStart = $now->modify('first day of this month')->setTime(0, 0, 0);
        $nextMonthStart = $now->modify('first day of next month')->setTime(0, 0, 0);

        // 1a. Revenu Mensuel : somme réelle des paiements réussis durant le mois en cours
        $monthlyCollected = (float) ($this->em->createQueryBuilder()
            ->select('COALESCE(SUM(sp.amount), 0)')
            ->from(\App\Entity\SubscriptionPayment::class, 'sp')
            ->andWhere('sp.status = :success')
            ->andWhere('sp.paidAt >= :monthStart')
            ->andWhere('sp.paidAt < :nextMonthStart')
            ->setParameter('success', \App\Enum\SubscriptionPaymentStatus::Success)
            ->setParameter('monthStart', $monthStart)
            ->setParameter('nextMonthStart', $nextMonthStart)
            ->getQuery()
            ->getSingleScalarResult() ?? 0);

        // 1b. Dernier Encaissé : montant du dernier règlement confirmé
        $lastPayment = $this->em->getRepository(\App\Entity\SubscriptionPayment::class)->findOneBy(
            ['status' => \App\Enum\SubscriptionPaymentStatus::Success],
            ['paidAt' => 'DESC', 'id' => 'DESC']
        );
        $lastCollected = $lastPayment instanceof \App\Entity\SubscriptionPayment
            ? (float) $lastPayment->getAmount()
            : 0.0;

        // 2. Montant réellement payé par souscription (Success)
        /** @var list<array{subId: int, totalPaid: string}> $paidRows */
        $paidRows = $this->em->createQueryBuilder()
            ->select('IDENTITY(sp.subscription) AS subId', 'SUM(sp.amount) AS totalPaid')
            ->from(\App\Entity\SubscriptionPayment::class, 'sp')
            ->andWhere('sp.status = :success')
            ->groupBy('sp.subscription')
            ->setParameter('success', \App\Enum\SubscriptionPaymentStatus::Success)
            ->getQuery()
            ->getResult();

        $paidAmountBySubId = [];
        foreach ($paidRows as $row) {
            $paidAmountBySubId[(int) $row['subId']] = (float) $row['totalPaid'];
        }


        // 3. Récupération filtrée (Top 25) des agences et de leur couverture active cumulée
        $filterAgency = $filters['agency'] ?? null;
        $filterPlanId = (int) ($filters['plan_id'] ?? 0);
        $filterStatus = trim((string) ($filters['status'] ?? ''));
        $hasFilters = ($filterAgency instanceof Agency) || $filterPlanId > 0 || '' !== $filterStatus;

        $agencyQb = $this->em->createQueryBuilder()
            ->select('a')
            ->from(Agency::class, 'a')
            ->orderBy('a.createdAt', 'DESC')
            ->addOrderBy('a.id', 'DESC');

        if ($filterAgency instanceof Agency) {
            $agencyQb->andWhere('a = :filterAgency')->setParameter('filterAgency', $filterAgency);
        } elseif (!$hasFilters) {
            $agencyQb->setMaxResults(25);
        }

        /** @var list<Agency> $allAgencies */
        $allAgencies = $agencyQb->getQuery()->getResult();
        $agencyIds = array_map(static fn(Agency $a): int => (int) $a->getId(), $allAgencies);

        /** @var array<int, list<Subscription>> $subsByAgency */
        $subsByAgency = [];

        if ([] !== $agencyIds) {
            /** @var list<Subscription> $subs */
            $subs = $this->em->createQueryBuilder()
                ->select('s', 'a', 'p', 'c')
                ->from(Subscription::class, 's')
                ->join('s.agency', 'a')
                ->join('s.plan', 'p')
                ->join('p.currency', 'c')
                ->andWhere('s.agency IN (:agencyIds)')
                ->setParameter('agencyIds', $agencyIds)
                ->orderBy('s.startAt', 'ASC')
                ->addOrderBy('s.endAt', 'ASC')
                ->getQuery()
                ->getResult();

            foreach ($subs as $sub) {
                $subsByAgency[(int) $sub->getAgency()?->getId()][] = $sub;
            }
        }

        // Calcul global des alertes d'échéance (< 7 jours) sur l'ensemble du réseau
        $activeMaxRows = $this->em->createQueryBuilder()
            ->select('IDENTITY(s.agency) AS agencyId', 'MAX(s.endAt) AS maxEndAt')
            ->from(Subscription::class, 's')
            ->andWhere('s.status = :active')
            ->andWhere('s.endAt > :now')
            ->groupBy('s.agency')
            ->setParameter('active', SubscriptionStatus::Active)
            ->setParameter('now', $now)
            ->getQuery()
            ->getResult();

        $pendingExpirations = 0;
        foreach ($activeMaxRows as $row) {
            $maxEnd = $row['maxEndAt'] instanceof \DateTimeImmutable
                ? $row['maxEndAt']
                : new \DateTimeImmutable((string) $row['maxEndAt']);
            if ($maxEnd <= $inSevenDays) {
                ++$pendingExpirations;
            }
        }

        $subscriptionsList = [];

        $subscriptionsList = [];

        foreach ($allAgencies as $agency) {
            $agencyId = (int) $agency->getId();
            $agencySubs = $subsByAgency[$agencyId] ?? [];

            if ([] === $agencySubs) {
                if ($filterPlanId > 0 || ('' !== $filterStatus && 'unsubscribed' !== $filterStatus)) {
                    continue;
                }
                $subscriptionsList[] = [
                    'id'               => null,
                    'agency_id'        => $agencyId,
                    'agency_code'      => (string) $agency->getCode(),
                    'agency_name'      => (string) $agency->getName(),
                    'plan_name'        => 'Aucun forfait souscrit',
                    'start_at'         => null,
                    'end_at'           => null,
                    'price'            => 0.0,
                    'currency'         => 'USD',
                    'status'           => 'unsubscribed',
                    'is_expiring_soon' => false,
                    'agency_phone' => (string) ($agency->getPhone() ?? ''),

                ];
                continue;
            }

            $activeSubs = array_values(array_filter(
                $agencySubs,
                static fn(Subscription $s): bool => SubscriptionStatus::Active === $s->getStatus() && null !== $s->getEndAt() && $s->getEndAt() > $now
            ));

            if ([] !== $activeSubs) {
                $currentSub = $activeSubs[0];
                $plan = $currentSub->getPlan();
                if ($filterPlanId > 0 && (int) $plan?->getId() !== $filterPlanId) {
                    continue;
                }

                $cumulativeStart = $currentSub->getStartAt();
                $cumulativeEnd = $currentSub->getEndAt();
                $totalPaidActive = 0.0;

                foreach ($activeSubs as $aSub) {
                    $sStart = $aSub->getStartAt();
                    $sEnd = $aSub->getEndAt();
                    if (null !== $sStart && null !== $sEnd && null !== $cumulativeEnd && $sStart <= $cumulativeEnd->modify('+1 day')) {
                        if ($sEnd > $cumulativeEnd) {
                            $cumulativeEnd = $sEnd;
                        }
                        $totalPaidActive += $paidAmountBySubId[(int) $aSub->getId()] ?? 0.0;
                    }
                }

                $lastActiveSub = end($activeSubs);
                $isPaid = $totalPaidActive > 0.0;
                $isExpiringSoon = null !== $cumulativeEnd && $cumulativeEnd <= $inSevenDays;

                if ('expiring_soon' === $filterStatus) {
                    if (!$isExpiringSoon) {
                        continue;
                    }
                } elseif ('' !== $filterStatus && SubscriptionStatus::Active->value !== $filterStatus) {
                    continue;
                }

                $subscriptionsList[] = [
                    'id'               => (int) $lastActiveSub->getId(),
                    'agency_id'        => $agencyId,
                    'agency_code'      => (string) $agency->getCode(),
                    'agency_name'      => (string) $agency->getName(),
                    'plan_name'        => $isPaid
                        ? (string) $plan?->getName()
                        : sprintf('%s (Essai Promo)', (string) $plan?->getName()),
                    'start_at'         => $cumulativeStart,
                    'end_at'           => $cumulativeEnd,
                    'price'            => $totalPaidActive,
                    'currency'         => (string) $plan?->getCurrency()?->getCode(),
                    'status'           => SubscriptionStatus::Active->value,
                    'is_expiring_soon' => $isExpiringSoon,
                    'agency_phone' => (string) ($agency->getPhone() ?? ''),

                ];
            } else {
                /** @var Subscription $lastSub */
                $lastSub = end($agencySubs);
                $plan = $lastSub->getPlan();
                if ($filterPlanId > 0 && (int) $plan?->getId() !== $filterPlanId) {
                    continue;
                }
                if ('' !== $filterStatus && $lastSub->getStatus()->value !== $filterStatus) {
                    continue;
                }

                $paidAmt = $paidAmountBySubId[(int) $lastSub->getId()] ?? 0.0;

                $subscriptionsList[] = [
                    'id'               => (int) $lastSub->getId(),
                    'agency_id'        => $agencyId,
                    'agency_code'      => (string) $agency->getCode(),
                    'agency_name'      => (string) $agency->getName(),
                    'plan_name'        => $paidAmt > 0
                        ? (string) $plan?->getName()
                        : sprintf('%s (En attente / Expiré)', (string) $plan?->getName()),
                    'start_at'         => $lastSub->getStartAt(),
                    'end_at'           => $lastSub->getEndAt(),
                    'price'            => $paidAmt,
                    'currency'         => (string) $plan?->getCurrency()?->getCode(),
                    'status'           => $lastSub->getStatus()->value,
                    'is_expiring_soon' => false,
                    'agency_phone' => (string) ($agency->getPhone() ?? ''),

                ];
            }

            if (\count($subscriptionsList) >= 25) {
                break;
            }
        }

        return [
            'stats' => [
                'mrr'                 => $monthlyCollected,
                'pending_expirations' => $pendingExpirations,
                'monthly_collected'   => $lastCollected,
            ],
            'subscriptions_list' => $subscriptionsList,
            'active_plans'       => $this->em->getRepository(SubscriptionPlan::class)->findBy(['status' => ActiveStatus::Active], ['price' => 'ASC']),
            'sub_filters'        => [
                'has_active' => $hasFilters,
                'plan_id'    => $filterPlanId,
                'status'     => $filterStatus,
            ],
        ];
    } //getOverview




    public function cancelSubscription(Subscription $subscription): void
    {
        $subscription->setStatus(SubscriptionStatus::Cancelled);

        $payment = $this->em->getRepository(\App\Entity\SubscriptionPayment::class)->findOneBy([
            'subscription' => $subscription,
        ]);

        if ($payment instanceof \App\Entity\SubscriptionPayment) {
            $payment->setStatus(\App\Enum\SubscriptionPaymentStatus::Failed);
            $invoice = $payment->getInvoice();
            if ($invoice instanceof Invoice) {
                $invoice->setStatus(InvoiceStatus::Cancelled);
            }
        }

        $this->em->flush();
    }



    /**
     * @return array{agencies: list<Agency>, plans: list<SubscriptionPlan>}
     */
    public function getFormOptions(): array
    {
        return [
            'agencies' => $this->em->getRepository(Agency::class)->findBy([], ['name' => 'ASC']),
            'plans'    => $this->em->getRepository(SubscriptionPlan::class)->findBy(['status' => ActiveStatus::Active], ['price' => 'ASC']),
        ];
    }







    /**
     * createOrRenewFromDto
     */
    public function createOrRenewFromDto(User $platformActor, \App\Dto\admin\platform\SubscriptionFormData $dto): Subscription
    {
        return $this->createOrRenewSubscription($platformActor, [
            'agency_id'      => $dto->agency?->getId(),
            'plan_id'        => $dto->plan?->getId(),
            'start_at'       => $dto->startAt?->format('Y-m-d'),
            'end_at'         => $dto->endAt?->format('Y-m-d'),
            'price'          => $dto->price,
            'payment_method' => $dto->paymentMethod?->value,
            'discount_id'    => $dto->discountId,
        ]);
    }//createOrRenewFromDto



    /**
     * Crée ou prolonge une souscription en appliquant automatiquement :
     * - L'essai gratuit de lancement (0$) sur le 1er mois si disponible sur le forfait
     * - La remise -50% (PlatformDiscount) sur le 2e mois (1 fois par agence, plafond 5 agences)
     * - L'étalement multi-mois automatique si l'agence paie plusieurs mois d'avance.
     *
     * @param array<string, mixed> $payload
     */

    public function createOrRenewSubscription(User $platformActor, array $payload): Subscription
    {
        $agencyId = (int) ($payload['agency_id'] ?? 0);
        $planId = (int) ($payload['plan_id'] ?? 0);

        $agency = $this->em->getRepository(Agency::class)->find($agencyId);
        $plan = $this->em->getRepository(SubscriptionPlan::class)->find($planId);

        if (!$agency instanceof Agency || !$plan instanceof SubscriptionPlan) {
            throw new \DomainException('Agence ou forfait invalide.');
        }

        $now = new \DateTimeImmutable();
        $cursorStart = new \DateTimeImmutable((string) ($payload['start_at'] ?? $now->format('Y-m-d')) . ' 00:00:00');
        $firstEnd = new \DateTimeImmutable((string) ($payload['end_at'] ?? $now->modify('+30 days')->format('Y-m-d')) . ' 23:59:59');

        if ($firstEnd <= $cursorStart) {
            throw new \DomainException('La date de fin doit être postérieure à la date de prise d\'effet.');
        }

        $planPrice = round((float) ($plan->getPrice() ?? 0), 2);
        $days = (int) ($plan->getDurationDays() ?? 30);

        $existingSubCount = (int) $this->em->createQueryBuilder()
            ->select('COUNT(s.id)')
            ->from(Subscription::class, 's')
            ->andWhere('s.agency = :agency')
            ->setParameter('agency', $agency)
            ->getQuery()
            ->getSingleScalarResult();

        $freeTrialAvailable = false;
        if (0 === $existingSubCount && $plan->hasActiveLaunchPromo($now)) {
            $maxPromoAgencies = $plan->getPromoMaxAgencies();
            if (null === $maxPromoAgencies) {
                $freeTrialAvailable = true;
            } else {
                $qb = $this->em->createQueryBuilder()
                    ->select('COUNT(DISTINCT IDENTITY(s.agency))')
                    ->from(Subscription::class, 's')
                    ->andWhere('s.plan = :plan')
                    ->setParameter('plan', $plan);
                if (null !== $plan->getPromoStartsAt()) {
                    $qb->andWhere('s.createdAt >= :pStart')->setParameter('pStart', $plan->getPromoStartsAt());
                }
                $freeTrialAvailable = ((int) $qb->getQuery()->getSingleScalarResult()) < $maxPromoAgencies;
            }
        }

        $launchDiscount = $this->findAvailableActiveDiscount($agency, $now);

        $paidInput = isset($payload['price']) && '' !== trim((string) $payload['price'])
            ? round((float) $payload['price'], 2)
            : $planPrice;

        if ($paidInput <= 0 && !$freeTrialAvailable && $planPrice > 0) {
            throw new \DomainException('Le montant versé doit être supérieur à 0.');
        }

        $actor = null !== $platformActor->getId()
            ? ($this->em->find(User::class, (int) $platformActor->getId()) ?? $platformActor)
            : $platformActor;

        $rawMethod = (string) ($payload['payment_method'] ?? 'manual');
        $method = \App\Enum\SubscriptionPaymentMethod::tryFrom($rawMethod) ?? \App\Enum\SubscriptionPaymentMethod::Manual;

        return $this->em->wrapInTransaction(function () use (
            $actor,
            $agency,
            $plan,
            $cursorStart,
            $firstEnd,
            $days,
            $planPrice,
            $existingSubCount,
            $freeTrialAvailable,
            $launchDiscount,
            $paidInput,
            $method,
            $now
        ): Subscription {
            $remainingBudget = $paidInput;
            $cycleIndex = $existingSubCount;
            $currentStart = $cursorStart;
            $firstCreatedSub = null;
            $discountConsumed = false;
            /** @var list<array{subscription: Subscription, invoice: Invoice, paid: float}> $paidCycles */
            $paidCycles = [];

            do {
                $currentEnd = 0 === ($cycleIndex - $existingSubCount)
                    ? $firstEnd
                    : $currentStart->modify(sprintf('+%d days', $days));

                $cycleSubtotal = $planPrice;
                $cycleDiscountAmt = 0.0;
                $appliedDiscountEntity = null;

                if (0 === $cycleIndex && $freeTrialAvailable) {
                    $cycleDiscountAmt = $planPrice;
                } elseif (!$discountConsumed && $launchDiscount instanceof \App\Entity\PlatformDiscount) {
                    $val = (float) $launchDiscount->getValue();
                    $cycleDiscountAmt = \App\Enum\FeeType::Percent === $launchDiscount->getType()
                        ? round(($planPrice * $val) / 100, 2)
                        : min($planPrice, round($val, 2));
                    $appliedDiscountEntity = $launchDiscount;
                    $discountConsumed = true;
                }

                $cycleNetDue = max(0.0, round($cycleSubtotal - $cycleDiscountAmt, 2));
                $cyclePaid = min($remainingBudget, $cycleNetDue);
                $cycleBalance = max(0.0, round($cycleNetDue - $cyclePaid, 2));
                $isFullyPaid = $cycleBalance <= 0.0;

                $invoice = (new Invoice())
                    ->setInvoiceNumber($this->referenceGenerator->next(Invoice::class, 'invoiceNumber', 'INV'))
                    ->setAgency($agency)
                    ->setType(InvoiceType::Subscription)
                    ->setAmount(number_format($cycleNetDue, 2, '.', ''))
                    ->setCurrency($plan->getCurrency())
                    ->setStatus($isFullyPaid ? InvoiceStatus::Paid : InvoiceStatus::Issued)
                    ->setIssuedAt($now)
                    ->setPaidAt($isFullyPaid ? $now : null)
                    ->setPeriodStart($currentStart)
                    ->setPeriodEnd($currentEnd)
                    ->setSubtotal(number_format($cycleSubtotal, 2, '.', ''))
                    ->setDiscountTotal(number_format($cycleDiscountAmt, 2, '.', ''))
                    ->setTotal(number_format($cycleNetDue, 2, '.', ''))
                    ->setBalanceDue(number_format($cycleBalance, 2, '.', ''))
                    ->setCreatedBy($actor);
                $this->em->persist($invoice);

                if ($appliedDiscountEntity instanceof \App\Entity\PlatformDiscount && $cycleDiscountAmt > 0) {
                    $invDiscount = (new \App\Entity\InvoicePlatformDiscount())
                        ->setInvoice($invoice)
                        ->setPlatformDiscount($appliedDiscountEntity)
                        ->setAmount(number_format($cycleDiscountAmt, 2, '.', ''))
                        ->setCurrency($plan->getCurrency());
                    $this->em->persist($invDiscount);

                    $appliedDiscountEntity->setUsedCount($appliedDiscountEntity->getUsedCount() + 1);
                }

                $subStatus = !$isFullyPaid
                    ? SubscriptionStatus::Suspended
                    : ($currentEnd > $now ? SubscriptionStatus::Active : SubscriptionStatus::Expired);

                $subscription = (new Subscription())
                    ->setAgency($agency)
                    ->setPlan($plan)
                    ->setStartAt($currentStart)
                    ->setEndAt($currentEnd)
                    ->setStatus($subStatus)
                    ->setCreatedBy($actor);
                $this->em->persist($subscription);

                if (null === $firstCreatedSub) {
                    $firstCreatedSub = $subscription;
                }

                if ($cyclePaid > 0) {
                    $payment = (new \App\Entity\SubscriptionPayment())
                        ->setSubscription($subscription)
                        ->setInvoice($invoice)
                        ->setAmount(number_format($cyclePaid, 2, '.', ''))
                        ->setCurrency($plan->getCurrency())
                        ->setMethod($method)
                        ->setPaidAt($now)
                        ->setStatus(\App\Enum\SubscriptionPaymentStatus::Success)
                        ->setReference($this->referenceGenerator->next(\App\Entity\SubscriptionPayment::class, 'reference', 'SUBP'))
                        ->setConfirmedBy($actor)
                        ->setConfirmedAt($now)
                        ->setCreatedBy($actor);
                    $this->em->persist($payment);

                    $paidCycles[] = [
                        'subscription' => $subscription,
                        'invoice'      => $invoice,
                        'paid'         => $cyclePaid,
                    ];
                }

                $remainingBudget = round($remainingBudget - $cyclePaid, 2);
                $currentStart = $currentEnd;
                ++$cycleIndex;
            } while ($remainingBudget > 0 && $planPrice > 0);

            $planCurrency = $plan->getCurrency();
            if ([] !== $paidCycles && null !== $planCurrency) {
                $this->em->flush();
                foreach ($paidCycles as $cycle) {
                    $this->commissionService->generateCommissionsForAgencySubscription(
                        $agency,
                        $cycle['subscription'],
                        $cycle['paid'],
                        $planCurrency
                    );
                    $this->recordLedgerInIfSessionOpen(
                        $actor,
                        $cycle['invoice'],
                        $cycle['paid'],
                        $planCurrency,
                        sprintf('Encaissement abonnement %s (%s)', $agency->getName(), $cycle['invoice']->getInvoiceNumber())
                    );
                }
            }

            /** @var Subscription $firstCreatedSub */
            return $firstCreatedSub;
        });
    }

    public function findEligibleLaunchDiscount(Agency $agency, ?\DateTimeImmutable $at = null): ?\App\Entity\PlatformDiscount
    {
        return $this->findAvailableActiveDiscount($agency, $at ?? new \DateTimeImmutable());
    }
    private function findAvailableActiveDiscount(Agency $agency, \DateTimeImmutable $at): ?\App\Entity\PlatformDiscount
    {
        $discount = $this->em->createQueryBuilder()
            ->select('d')
            ->from(\App\Entity\PlatformDiscount::class, 'd')
            ->andWhere('d.status = :active')
            ->andWhere('d.validFrom <= :now')
            ->andWhere('d.validUntil IS NULL OR d.validUntil >= :now')
            ->andWhere('d.maxUses IS NULL OR d.usedCount < d.maxUses')
            ->setParameter('active', \App\Enum\PlatformDiscountStatus::Active)
            ->setParameter('now', $at)
            ->orderBy('d.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
        if (!$discount instanceof \App\Entity\PlatformDiscount) {
            return null;
        }
        $alreadyUsed = (int) $this->em->createQueryBuilder()
            ->select('COUNT(ipd.id)')
            ->from(\App\Entity\InvoicePlatformDiscount::class, 'ipd')
            ->join('ipd.invoice', 'inv')
            ->andWhere('inv.agency = :agency')
            ->andWhere('ipd.platformDiscount = :discount')
            ->setParameter('agency', $agency)
            ->setParameter('discount', $discount)
            ->getQuery()
            ->getSingleScalarResult();
        return 0 === $alreadyUsed ? $discount : null;
    }
    public function recordInstallmentPayment(
        User $platformActor,
        Invoice $invoice,
        float $amountPaid,
        string $rawMethod = 'manual',
        ?\DateTimeImmutable $customStartAt = null
    ): void {
        $currentDue = round((float) $invoice->getBalanceDue(), 2);
        $amountPaid = round($amountPaid, 2);
        if ($amountPaid <= 0) {
            throw new \DomainException('Le montant encaissé doit être strictement supérieur à 0.');
        }
        $now = new \DateTimeImmutable();
        $method = \App\Enum\SubscriptionPaymentMethod::tryFrom($rawMethod) ?? \App\Enum\SubscriptionPaymentMethod::Manual;
        $existingPayment = $this->em->getRepository(\App\Entity\SubscriptionPayment::class)->findOneBy([
            'invoice' => $invoice,
        ]);
        $subscription = $existingPayment?->getSubscription();
        $appliedToCurrent = min($amountPaid, $currentDue);
        $advanceSurplus = max(0.0, round($amountPaid - $currentDue, 2));
        $newBalance = max(0.0, round($currentDue - $appliedToCurrent, 2));
        $isFullyPaid = $newBalance <= 0.0;
        $actor = null !== $platformActor->getId()
            ? ($this->em->find(User::class, (int) $platformActor->getId()) ?? $platformActor)
            : $platformActor;
        $this->em->wrapInTransaction(function () use (
            $actor,
            $invoice,
            $subscription,
            $appliedToCurrent,
            $advanceSurplus,
            $newBalance,
            $isFullyPaid,
            $method,
            $customStartAt,
            $now
        ): void {
            /** @var list<array{subscription: Subscription, invoice: Invoice, paid: float}> $paidCycles */
            $paidCycles = [];
            $invoice->setBalanceDue(number_format($newBalance, 2, '.', ''));
            if ($isFullyPaid) {
                $invoice->setStatus(InvoiceStatus::Paid);
                $invoice->setPaidAt($now);
                if ($subscription instanceof Subscription) {
                    $days = (int) ($subscription->getPlan()?->getDurationDays() ?? 30);
                    $effectiveStart = $customStartAt
                        ?? ($subscription->getStartAt() < $now ? $now : $subscription->getStartAt());
                    $effectiveEnd = $effectiveStart->modify(sprintf('+%d days', $days));
                    $subscription
                        ->setStartAt($effectiveStart)
                        ->setEndAt($effectiveEnd)
                        ->setStatus(SubscriptionStatus::Active);
                    $invoice
                        ->setPeriodStart($effectiveStart)
                        ->setPeriodEnd($effectiveEnd);
                }
            }
            if ($subscription instanceof Subscription && $appliedToCurrent > 0) {
                $payment = (new \App\Entity\SubscriptionPayment())
                    ->setSubscription($subscription)
                    ->setInvoice($invoice)
                    ->setAmount(number_format($appliedToCurrent, 2, '.', ''))
                    ->setCurrency($invoice->getCurrency())
                    ->setMethod($method)
                    ->setPaidAt($now)
                    ->setStatus(\App\Enum\SubscriptionPaymentStatus::Success)
                    ->setReference($this->referenceGenerator->next(\App\Entity\SubscriptionPayment::class, 'reference', 'SUBP'))
                    ->setConfirmedBy($actor)
                    ->setConfirmedAt($now)
                    ->setCreatedBy($actor);
                $this->em->persist($payment);
                $paidCycles[] = [
                    'subscription' => $subscription,
                    'invoice'      => $invoice,
                    'paid'         => $appliedToCurrent,
                ];
            }
            if ($advanceSurplus > 0 && $subscription instanceof Subscription && null !== $subscription->getPlan()) {
                $plan = $subscription->getPlan();
                $agency = $subscription->getAgency();
                $remainingSurplus = $advanceSurplus;
                $cursorStart = $subscription->getEndAt() ?? $now;
                $days = (int) ($plan->getDurationDays() ?? 30);
                $planPrice = round((float) $plan->getPrice(), 2);
                while ($remainingSurplus > 0 && $planPrice > 0) {
                    $cursorEnd = $cursorStart->modify(sprintf('+%d days', $days));
                    $cycleApplied = min($remainingSurplus, $planPrice);
                    $cycleBalance = max(0.0, round($planPrice - $cycleApplied, 2));
                    $cyclePaid = $cycleBalance <= 0.0;
                    $cycleInvoice = (new Invoice())
                        ->setInvoiceNumber($this->referenceGenerator->next(Invoice::class, 'invoiceNumber', 'INV'))
                        ->setAgency($agency)
                        ->setType(InvoiceType::Subscription)
                        ->setAmount(number_format($planPrice, 2, '.', ''))
                        ->setCurrency($plan->getCurrency())
                        ->setStatus($cyclePaid ? InvoiceStatus::Paid : InvoiceStatus::Issued)
                        ->setIssuedAt($now)
                        ->setPaidAt($cyclePaid ? $now : null)
                        ->setPeriodStart($cursorStart)
                        ->setPeriodEnd($cursorEnd)
                        ->setSubtotal(number_format($planPrice, 2, '.', ''))
                        ->setDiscountTotal('0.00')
                        ->setTotal(number_format($planPrice, 2, '.', ''))
                        ->setBalanceDue(number_format($cycleBalance, 2, '.', ''))
                        ->setCreatedBy($actor);
                    $this->em->persist($cycleInvoice);
                    $cycleSub = (new Subscription())
                        ->setAgency($agency)
                        ->setPlan($plan)
                        ->setStartAt($cursorStart)
                        ->setEndAt($cursorEnd)
                        ->setStatus($cyclePaid ? SubscriptionStatus::Active : SubscriptionStatus::Suspended)
                        ->setCreatedBy($actor);
                    $this->em->persist($cycleSub);
                    $cyclePayment = (new \App\Entity\SubscriptionPayment())
                        ->setSubscription($cycleSub)
                        ->setInvoice($cycleInvoice)
                        ->setAmount(number_format($cycleApplied, 2, '.', ''))
                        ->setCurrency($plan->getCurrency())
                        ->setMethod($method)
                        ->setPaidAt($now)
                        ->setStatus(\App\Enum\SubscriptionPaymentStatus::Success)
                        ->setReference($this->referenceGenerator->next(\App\Entity\SubscriptionPayment::class, 'reference', 'SUBP'))
                        ->setConfirmedBy($actor)
                        ->setConfirmedAt($now)
                        ->setCreatedBy($actor);
                    $this->em->persist($cyclePayment);
                    $paidCycles[] = [
                        'subscription' => $cycleSub,
                        'invoice'      => $cycleInvoice,
                        'paid'         => $cycleApplied,
                    ];
                    $remainingSurplus = round($remainingSurplus - $cycleApplied, 2);
                    $cursorStart = $cursorEnd;
                }
            }
            if ([] !== $paidCycles && $subscription instanceof Subscription) {
                $targetAgency = $subscription->getAgency();
                $targetCurrency = $invoice->getCurrency();
                if ($targetAgency instanceof Agency && null !== $targetCurrency) {
                    $this->em->flush();
                    foreach ($paidCycles as $cycle) {
                        $this->commissionService->generateCommissionsForAgencySubscription(
                            $targetAgency,
                            $cycle['subscription'],
                            $cycle['paid'],
                            $targetCurrency
                        );
                        $this->recordLedgerInIfSessionOpen(
                            $actor,
                            $cycle['invoice'],
                            $cycle['paid'],
                            $targetCurrency,
                            sprintf('Encaissement abonnement %s (%s)', $targetAgency->getName(), $cycle['invoice']->getInvoiceNumber())
                        );
                    }
                }
            }
        });
    }
    private function recordLedgerInIfSessionOpen(
        User $actor,
        Invoice $invoice,
        float $amount,
        \App\Entity\Currency $currency,
        string $description
    ): void {
        if ($amount <= 0.0) {
            return;
        }
        $openSession = $this->em->getRepository(\App\Entity\PlatformCashSession::class)->findOneBy(
            ['status' => \App\Enum\CashSessionStatus::Opened],
            ['openedAt' => 'DESC']
        );
        if (!$openSession instanceof \App\Entity\PlatformCashSession) {
            return;
        }
        $op = (new \App\Entity\PlatformFinancialOperation())
            ->setPlatformCashSession($openSession)
            ->setOperationType(\App\Enum\PlatformOperationType::SubscriptionPayment)
            ->setType(\App\Enum\FlowType::In)
            ->setReferenceType(\App\Enum\PlatformReferenceType::Invoice)
            ->setReferenceId((int) ($invoice->getId() ?? 0))
            ->setAmount(number_format(round($amount, 2), 2, '.', ''))
            ->setCurrency($currency)
            ->setCreatedBy($actor)
            ->setDescription($description);
        $this->em->persist($op);
    }
}
