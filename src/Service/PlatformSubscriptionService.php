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

        // 1. Somme réelle des paiements d'abonnement réussis durant le mois en cours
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

        // 2. Identifiants des souscriptions ayant au moins un paiement confirmé (Success)
        /** @var list<int> $paidSubIds */
        $paidSubIds = array_map(
            'intval',
            $this->em->createQueryBuilder()
                ->select('DISTINCT IDENTITY(sp.subscription)')
                ->from(\App\Entity\SubscriptionPayment::class, 'sp')
                ->andWhere('sp.status = :success')
                ->setParameter('success', \App\Enum\SubscriptionPaymentStatus::Success)
                ->getQuery()
                ->getSingleColumnResult()
        );
        $paidLookup = array_flip($paidSubIds);

                // 3. Liste des souscriptions (1 seule ligne par agence : la licence la plus récente)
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

        $pendingExpirations = 0;
        $subscriptionsList = [];
        $seenAgencyIds = [];

        foreach ($subs as $sub) {
            $agency = $sub->getAgency();
            $agencyId = (int) $agency?->getId();

            // Ignorer les anciens contrats archivés d'une agence déjà affichée
            if (isset($seenAgencyIds[$agencyId])) {
                continue;
            }
            $seenAgencyIds[$agencyId] = true;

            $plan = $sub->getPlan();
            $endAt = $sub->getEndAt();
            $isPaid = isset($paidLookup[(int) $sub->getId()]);
            $effectivePrice = $isPaid ? (float) ($plan?->getPrice() ?? 0) : 0.0;

            if (SubscriptionStatus::Active === $sub->getStatus() && null !== $endAt && $endAt > $now && $endAt <= $inSevenDays) {
                ++$pendingExpirations;
            }

            $subscriptionsList[] = [
                'id'          => (int) $sub->getId(),
                'agency_code' => (string) $agency?->getCode(),
                'agency_name' => (string) $agency?->getName(),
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
                'mrr'                 => $monthlyCollected,
                'pending_expirations' => $pendingExpirations,
                'monthly_collected'   => $monthlyCollected,
            ],
            'subscriptions_list' => $subscriptionsList,
            'platform_plans'     => $this->planCatalog->activePlans(),
            'system_features'    => $systemFeatures,
        ];
    }//getOverview


    /**
     * Crée ou prolonge une souscription, émet la facture d'abonnement et enregistre le paiement SubscriptionPayment.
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

        $amount = number_format((float) ($payload['price'] ?? $plan->getPrice()), 2, '.', '');
        $rawMethod = (string) ($payload['payment_method'] ?? 'manual');
        $method = \App\Enum\SubscriptionPaymentMethod::tryFrom($rawMethod) ?? \App\Enum\SubscriptionPaymentMethod::Manual;

        return $this->em->wrapInTransaction(function () use ($platformActor, $agency, $plan, $startAt, $endAt, $amount, $method, $now): Subscription {
            $invoice = (new Invoice())
                ->setInvoiceNumber($this->referenceGenerator->next(Invoice::class, 'invoiceNumber', 'INV'))
                ->setAgency($agency)
                ->setType(InvoiceType::Subscription)
                ->setAmount($amount)
                ->setCurrency($plan->getCurrency())
                ->setStatus(InvoiceStatus::Paid)
                ->setIssuedAt($now)
                ->setPaidAt($now)
                ->setPeriodStart($startAt)
                ->setPeriodEnd($endAt)
                ->setSubtotal($amount)
                ->setDiscountTotal('0.00')
                ->setTotal($amount)
                ->setBalanceDue('0.00')
                ->setCreatedBy($platformActor);
            $this->em->persist($invoice);


            $subscription = (new Subscription())
                ->setAgency($agency)
                ->setPlan($plan)
                ->setStartAt($startAt)
                ->setEndAt($endAt)
                ->setStatus($endAt > $now ? SubscriptionStatus::Active : SubscriptionStatus::Expired)
                ->setCreatedBy($platformActor);
            $this->em->persist($subscription);

            $payment = (new \App\Entity\SubscriptionPayment())
                ->setSubscription($subscription)
                ->setInvoice($invoice)
                ->setAmount($amount)
                ->setCurrency($plan->getCurrency())
                ->setMethod($method)
                ->setPaidAt($now)
                ->setStatus(\App\Enum\SubscriptionPaymentStatus::Success)
                ->setReference($this->referenceGenerator->next(\App\Entity\SubscriptionPayment::class, 'reference', 'SUBP'))
                ->setConfirmedBy($platformActor)
                ->setConfirmedAt($now)
                ->setCreatedBy($platformActor);
            $this->em->persist($payment);

            return $subscription;
        });
    }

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
}
