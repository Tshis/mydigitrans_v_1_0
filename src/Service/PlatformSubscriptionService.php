<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Agency;
use App\Entity\Feature;
use App\Entity\Invoice;
use App\Entity\Subscription;
use App\Entity\SubscriptionPlan;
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
        private readonly SubscriptionPlanCatalog $planCatalog,
        private readonly ReferenceGenerator $referenceGenerator,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function getOverview(): array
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

        // 3. Récupération de toutes les agences et de leur licence la plus récente
        /** @var list<Agency> $allAgencies */
        $allAgencies = $this->em->getRepository(Agency::class)->findBy([], ['createdAt' => 'DESC', 'id' => 'DESC']);

        /** @var list<Subscription> $subs */
        $subs = $this->em->createQueryBuilder()
            ->select('s', 'a', 'p', 'c')
            ->from(Subscription::class, 's')
            ->join('s.agency', 'a')
            ->join('s.plan', 'p')
            ->join('p.currency', 'c')
            ->orderBy('s.endAt', 'DESC')
            ->addOrderBy('s.id', 'DESC')
            ->getQuery()
            ->getResult();

        $latestSubByAgency = [];
        foreach ($subs as $sub) {
            $agencyId = (int) $sub->getAgency()?->getId();
            if (!isset($latestSubByAgency[$agencyId])) {
                $latestSubByAgency[$agencyId] = $sub;
            }
        }

        $pendingExpirations = 0;
        $subscriptionsList = [];

        foreach ($allAgencies as $agency) {
            $agencyId = (int) $agency->getId();
            $sub = $latestSubByAgency[$agencyId] ?? null;

            if (!$sub instanceof Subscription) {
                $subscriptionsList[] = [
                    'id'          => null,
                    'agency_id'   => $agencyId,
                    'agency_code' => (string) $agency->getCode(),
                    'agency_name' => (string) $agency->getName(),
                    'plan_name'   => 'Aucun forfait souscrit',
                    'start_at'    => null,
                    'end_at'      => null,
                    'price'       => 0.0,
                    'currency'    => 'USD',
                    'status'      => 'unsubscribed',
                ];
                continue;
            }

            $plan = $sub->getPlan();
            $endAt = $sub->getEndAt();
            $isPaid = isset($paidAmountBySubId[(int) $sub->getId()]);
            $effectivePrice = $isPaid ? $paidAmountBySubId[(int) $sub->getId()] : 0.0;

            if (SubscriptionStatus::Active === $sub->getStatus() && null !== $endAt && $endAt > $now && $endAt <= $inSevenDays) {
                ++$pendingExpirations;
            }

            $subscriptionsList[] = [
                'id'          => (int) $sub->getId(),
                'agency_id'   => $agencyId,
                'agency_code' => (string) $agency->getCode(),
                'agency_name' => (string) $agency->getName(),
                'plan_name'   => $isPaid
                    ? (string) $plan?->getName()
                    : sprintf('%s (Essai Promo)', (string) $plan?->getName()),
                'start_at'    => $sub->getStartAt(),
                'end_at'      => $endAt,
                'price'       => $effectivePrice,
                'currency'    => (string) $plan?->getCurrency()?->getCode(),
                'status'      => $sub->getStatus()->value,
            ];
        }


        // 4. Catalogue des fonctionnalités système
        /** @var list<Feature> $features */
        $features = $this->em->getRepository(Feature::class)->findBy([], ['name' => 'ASC']);
        $systemFeatures = [];
        foreach ($features as $feat) {
            $systemFeatures[] = [
                'id'          => (int) $feat->getId(),
                'code'        => (string) $feat->getCode(),
                'name'        => (string) $feat->getName(),
                'description' => (string) ($feat->getDescription() ?? ''),
                'createdAt'   => $feat->getCreatedAt(),
                'status'      => $feat->getStatus()->value,
            ];
        }

        return [
            'stats' => [
                'mrr' => $monthlyCollected,
                'pending_expirations' => $pendingExpirations,
                'monthly_collected' => $lastCollected
            ],
            'subscriptions_list' => $subscriptionsList,
            'platform_plans'     => $this->planCatalog->activePlans(),
            'system_features'    => $systemFeatures,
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


    //----------

    /**
     * Méthode 1 : Vérifie si une agence est éligible à la remise lancement (-50% au 2e mois, max 5 agences, 1 fois par agence).
     */
    public function findEligibleLaunchDiscount(Agency $agency, ?\DateTimeImmutable $at = null): ?\App\Entity\PlatformDiscount
    {
        $at ??= new \DateTimeImmutable();

        // L'agence doit être exactement à son 1er renouvellement (elle a déjà 1 souscription initiale, pas encore 2)
        $subCount = (int) $this->em->createQueryBuilder()
            ->select('COUNT(s.id)')
            ->from(Subscription::class, 's')
            ->andWhere('s.agency = :agency')
            ->setParameter('agency', $agency)
            ->getQuery()
            ->getSingleScalarResult();

        if (1 !== $subCount) {
            return null;
        }

        /** @var list<\App\Entity\PlatformDiscount> $discounts */
        $discounts = $this->em->createQueryBuilder()
            ->select('d')
            ->from(\App\Entity\PlatformDiscount::class, 'd')
            ->andWhere('d.status = :active')
            ->andWhere('d.validFrom <= :now')
            ->andWhere('d.validUntil IS NULL OR d.validUntil >= :now')
            ->andWhere('d.maxUses IS NULL OR d.usedCount < d.maxUses')
            ->setParameter('active', \App\Enum\PlatformDiscountStatus::Active)
            ->setParameter('now', $at)
            ->orderBy('d.id', 'ASC')
            ->getQuery()
            ->getResult();

        foreach ($discounts as $discount) {
            $alreadyUsedByAgency = (int) $this->em->createQueryBuilder()
                ->select('COUNT(ipd.id)')
                ->from(\App\Entity\InvoicePlatformDiscount::class, 'ipd')
                ->join('ipd.invoice', 'inv')
                ->andWhere('inv.agency = :agency')
                ->andWhere('ipd.platformDiscount = :discount')
                ->setParameter('agency', $agency)
                ->setParameter('discount', $discount)
                ->getQuery()
                ->getSingleScalarResult();

            if (0 === $alreadyUsedByAgency) {
                return $discount;
            }
        }

        return null;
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
     * Crée ou prolonge une souscription, gère les paiements complets ou partiels (acompte),
     * applique la remise éventuelle (InvoicePlatformDiscount) et enregistre le paiement.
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
        $startAt = new \DateTimeImmutable((string) ($payload['start_at'] ?? $now->format('Y-m-d')) . ' 00:00:00');
        $endAt = new \DateTimeImmutable((string) ($payload['end_at'] ?? $now->modify('+30 days')->format('Y-m-d')) . ' 23:59:59');

        if ($endAt <= $startAt) {
            throw new \DomainException('La date de fin doit être postérieure à la date de prise d\'effet.');
        }

        $baseSubtotal = (float) ($plan->getPrice() ?? 0);
        $discountId = (int) ($payload['discount_id'] ?? 0);
        $discount = $discountId > 0
            ? $this->em->getRepository(\App\Entity\PlatformDiscount::class)->find($discountId)
            : null;

        // Re-vérification stricte côté serveur que l'agence est bien éligible à cette remise
        if ($discount instanceof \App\Entity\PlatformDiscount) {
            $eligible = $this->findEligibleLaunchDiscount($agency, $now);
            if (!$eligible instanceof \App\Entity\PlatformDiscount || $eligible->getId() !== $discount->getId()) {
                $discount = null;
            }
        }

        $discountAmountFloat = 0.0;
        if ($discount instanceof \App\Entity\PlatformDiscount) {
            $val = (float) $discount->getValue();
            $discountAmountFloat = \App\Enum\FeeType::Percent === $discount->getType()
                ? round(($baseSubtotal * $val) / 100, 2)
                : min($baseSubtotal, round($val, 2));
        }

        $expectedNetTotal = max(0.0, round($baseSubtotal - $discountAmountFloat, 2));
        $paidInput = isset($payload['price']) && '' !== trim((string) $payload['price'])
            ? round((float) $payload['price'], 2)
            : $expectedNetTotal;

        if ($paidInput <= 0 && $expectedNetTotal > 0) {
            throw new \DomainException('Le montant versé doit être supérieur à 0.');
        }

        if ($paidInput > $expectedNetTotal) {
            throw new \DomainException(sprintf(
                'Le montant versé (%s %s) dépasse le total exigé (%s %s).',
                number_format($paidInput, 2, ',', ' '),
                $plan->getCurrency()?->getCode(),
                number_format($expectedNetTotal, 2, ',', ' '),
                $plan->getCurrency()?->getCode()
            ));
        }

        $balanceDueFloat = max(0.0, round($expectedNetTotal - $paidInput, 2));
        $isFullyPaid = $balanceDueFloat <= 0.0;

        $subtotalStr = number_format($baseSubtotal, 2, '.', '');
        $discountStr = number_format($discountAmountFloat, 2, '.', '');
        $netTotalStr = number_format($expectedNetTotal, 2, '.', '');
        $paidStr = number_format($paidInput, 2, '.', '');
        $balanceDueStr = number_format($balanceDueFloat, 2, '.', '');

        $rawMethod = (string) ($payload['payment_method'] ?? 'manual');
        $method = \App\Enum\SubscriptionPaymentMethod::tryFrom($rawMethod) ?? \App\Enum\SubscriptionPaymentMethod::Manual;

        return $this->em->wrapInTransaction(function () use (
            $platformActor,
            $agency,
            $plan,
            $startAt,
            $endAt,
            $subtotalStr,
            $discountStr,
            $netTotalStr,
            $paidStr,
            $balanceDueStr,
            $paidInput,
            $isFullyPaid,
            $discount,
            $discountAmountFloat,
            $method,
            $now
        ): Subscription {
            $invoiceStatus = $isFullyPaid
                ? InvoiceStatus::Paid
                : (InvoiceStatus::tryFrom('partially_paid') ?? InvoiceStatus::Issued);

            $invoice = (new Invoice())
                ->setInvoiceNumber($this->referenceGenerator->next(Invoice::class, 'invoiceNumber', 'INV'))
                ->setAgency($agency)
                ->setType(InvoiceType::Subscription)
                ->setAmount($netTotalStr)
                ->setCurrency($plan->getCurrency())
                ->setStatus($invoiceStatus)
                ->setIssuedAt($now)
                ->setPaidAt($isFullyPaid ? $now : null)
                ->setPeriodStart($startAt)
                ->setPeriodEnd($endAt)
                ->setSubtotal($subtotalStr)
                ->setDiscountTotal($discountStr)
                ->setTotal($netTotalStr)
                ->setBalanceDue($balanceDueStr)
                ->setCreatedBy($platformActor);
            $this->em->persist($invoice);

            if ($discount instanceof \App\Entity\PlatformDiscount && $discountAmountFloat > 0) {
                $invoiceDiscount = (new \App\Entity\InvoicePlatformDiscount())
                    ->setInvoice($invoice)
                    ->setPlatformDiscount($discount)
                    ->setAmount($discountStr)
                    ->setCurrency($plan->getCurrency());
                $this->em->persist($invoiceDiscount);

                $discount->setUsedCount($discount->getUsedCount() + 1);
            }

            $subStatus = !$isFullyPaid
                ? SubscriptionStatus::Suspended
                : ($endAt > $now ? SubscriptionStatus::Active : SubscriptionStatus::Expired);

            $subscription = (new Subscription())
                ->setAgency($agency)
                ->setPlan($plan)
                ->setStartAt($startAt)
                ->setEndAt($endAt)
                ->setStatus($subStatus)
                ->setCreatedBy($platformActor);
            $this->em->persist($subscription);

            if ($paidInput > 0) {
                $payment = (new \App\Entity\SubscriptionPayment())
                    ->setSubscription($subscription)
                    ->setInvoice($invoice)
                    ->setAmount($paidStr)
                    ->setCurrency($plan->getCurrency())
                    ->setMethod($method)
                    ->setPaidAt($now)
                    ->setStatus(\App\Enum\SubscriptionPaymentStatus::Success)
                    ->setReference($this->referenceGenerator->next(\App\Entity\SubscriptionPayment::class, 'reference', 'SUBP'))
                    ->setConfirmedBy($platformActor)
                    ->setConfirmedAt($now)
                    ->setCreatedBy($platformActor);
                $this->em->persist($payment);
            }

            return $subscription;
        });
    }

    /**
     * Enregistre un versement complémentaire (solde d'acompte) sur une facture existante
     * et active automatiquement l'abonnement dès que le solde atteint 0.
     */
    public function recordInstallmentPayment(User $platformActor, Invoice $invoice, float $amountPaid, string $rawMethod = 'manual'): void
    {
        $currentDue = round((float) $invoice->getBalanceDue(), 2);
        $amountPaid = round($amountPaid, 2);

        if ($amountPaid <= 0 || $amountPaid > $currentDue) {
            throw new \DomainException(sprintf(
                'Montant invalide : le solde restant dû sur cette facture est de %s %s.',
                number_format($currentDue, 2, ',', ' '),
                $invoice->getCurrency()?->getCode()
            ));
        }

        $now = new \DateTimeImmutable();
        $newBalance = max(0.0, round($currentDue - $amountPaid, 2));
        $isFullyPaid = $newBalance <= 0.0;
        $method = \App\Enum\SubscriptionPaymentMethod::tryFrom($rawMethod) ?? \App\Enum\SubscriptionPaymentMethod::Manual;

        $existingPayment = $this->em->getRepository(\App\Entity\SubscriptionPayment::class)->findOneBy([
            'invoice' => $invoice,
        ]);
        $subscription = $existingPayment?->getSubscription();

        $this->em->wrapInTransaction(function () use (
            $platformActor,
            $invoice,
            $subscription,
            $amountPaid,
            $newBalance,
            $isFullyPaid,
            $method,
            $now
        ): void {
            $invoice->setBalanceDue(number_format($newBalance, 2, '.', ''));

            if ($isFullyPaid) {
                $invoice->setStatus(InvoiceStatus::Paid);
                $invoice->setPaidAt($now);

                if ($subscription instanceof Subscription && $subscription->getEndAt() > $now) {
                    $subscription->setStatus(SubscriptionStatus::Active);
                }
            }

            if ($subscription instanceof Subscription) {
                $payment = (new \App\Entity\SubscriptionPayment())
                    ->setSubscription($subscription)
                    ->setInvoice($invoice)
                    ->setAmount(number_format($amountPaid, 2, '.', ''))
                    ->setCurrency($invoice->getCurrency())
                    ->setMethod($method)
                    ->setPaidAt($now)
                    ->setStatus(\App\Enum\SubscriptionPaymentStatus::Success)
                    ->setReference($this->referenceGenerator->next(\App\Entity\SubscriptionPayment::class, 'reference', 'SUBP'))
                    ->setConfirmedBy($platformActor)
                    ->setConfirmedAt($now)
                    ->setCreatedBy($platformActor);
                $this->em->persist($payment);
            }
        });
    }
}
