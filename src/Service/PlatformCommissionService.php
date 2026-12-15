<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Commission;
use App\Entity\CommissionPayment;
use App\Entity\CommissionPaymentItem;
use App\Entity\CommissionRule;
use App\Entity\Currency;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\CommissionSourceType;
use App\Enum\CommissionStatus;
use App\Enum\PaidByType;
use App\Enum\ProcessStatus;
use Doctrine\ORM\EntityManagerInterface;

final class PlatformCommissionService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ReferenceGenerator $referenceGenerator,
    ) {}

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function getOverview(array $filters = []): array
    {
        $now = new \DateTimeImmutable();
        $monthStart = $now->modify('first day of this month')->setTime(0, 0, 0);
        $nextMonthStart = $now->modify('first day of next month')->setTime(0, 0, 0);

        // 1. KPIs du mois en cours
        $totalGenerated = (float) ($this->em->createQueryBuilder()
            ->select('COALESCE(SUM(c.amount), 0)')
            ->from(Commission::class, 'c')
            ->andWhere('c.status != :cancelled')
            ->andWhere('c.createdAt >= :mStart')
            ->andWhere('c.createdAt < :mEnd')
            ->setParameter('cancelled', CommissionStatus::Cancelled)
            ->setParameter('mStart', $monthStart)
            ->setParameter('mEnd', $nextMonthStart)
            ->getQuery()
            ->getSingleScalarResult() ?? 0);

        $totalPaid = (float) ($this->em->createQueryBuilder()
            ->select('COALESCE(SUM(cp.amount), 0)')
            ->from(CommissionPayment::class, 'cp')
            ->andWhere('cp.status = :success')
            ->andWhere('cp.paidAt >= :mStart')
            ->andWhere('cp.paidAt < :mEnd')
            ->setParameter('success', ProcessStatus::Success)
            ->setParameter('mStart', $monthStart)
            ->setParameter('mEnd', $nextMonthStart)
            ->getQuery()
            ->getSingleScalarResult() ?? 0);

        $totalToPay = (float) ($this->em->createQueryBuilder()
            ->select('COALESCE(SUM(c.amount), 0)')
            ->from(Commission::class, 'c')
            ->andWhere('c.status IN (:unpaidStatuses)')
            ->setParameter('unpaidStatuses', [CommissionStatus::Pending, CommissionStatus::Approved])
            ->getQuery()
            ->getSingleScalarResult() ?? 0);

        // 2. Onglet 1 : Registre des commissions (Top 25 filtrable par Bénéficiaire, Source et Statut)
        $filterUser = $filters['user'] ?? null;
        $filterSource = trim((string) ($filters['source_type'] ?? ''));
        $filterStatus = trim((string) ($filters['status'] ?? ''));
        $hasCommFilters = ($filterUser instanceof User) || '' !== $filterSource || '' !== $filterStatus;

        $commQb = $this->em->createQueryBuilder()
            ->select('c', 'u', 'cur')
            ->from(Commission::class, 'c')
            ->join('c.user', 'u')
            ->join('c.currency', 'cur')
            ->orderBy('c.createdAt', 'DESC')
            ->addOrderBy('c.id', 'DESC')
            ->setMaxResults(25);

        if ($filterUser instanceof User) {
            $commQb->andWhere('c.user = :fUser')->setParameter('fUser', $filterUser);
        }
        if ('' !== $filterSource && null !== ($enumSource = CommissionSourceType::tryFrom($filterSource))) {
            $commQb->andWhere('c.sourceType = :fSrc')->setParameter('fSrc', $enumSource);
        }
        if ('' !== $filterStatus && null !== ($enumStatus = CommissionStatus::tryFrom($filterStatus))) {
            $commQb->andWhere('c.status = :fSt')->setParameter('fSt', $enumStatus);
        }

        /** @var list<Commission> $commissions */
        $commissions = $commQb->getQuery()->getResult();
        $commissionsList = [];
        $sevenDaysAgo = $now->modify('-7 days');

        foreach ($commissions as $c) {
            $createdAt = $c->getCreatedAt() ?? $now;
            $commissionsList[] = [
                'id'          => (int) $c->getId(),
                'reference'   => (string) $c->getReference(),
                'user_id'     => (int) $c->getUser()?->getId(),
                'user_name'   => $c->getUser()?->getFullName() ?? '—',
                'user_code'   => (string) ($c->getUser()?->getCode() ?? ''),
                'sourceType'  => $c->getSourceType()->value,
                'sourceId'    => (int) $c->getSourceId(),
                'level'       => (int) $c->getLevel(),
                'percentage'  => (float) $c->getPercentage(),
                'amount'      => (float) $c->getAmount(),
                'currency'    => (string) ($c->getCurrency()?->getCode() ?? 'USD'),
                'createdAt'   => $createdAt,
                'status'      => $c->getStatus()->value,
                'is_eligible' => CommissionStatus::Pending === $c->getStatus() && $createdAt <= $sevenDaysAgo,
            ];
        }

        // 3. Onglet 2 : Règles d'attribution (CommissionRule)
        /** @var list<CommissionRule> $rules */
        $rules = $this->em->getRepository(CommissionRule::class)->findBy([], ['sourceType' => 'ASC', 'level' => 'ASC']);
        $rulesList = [];
        foreach ($rules as $r) {
            $rulesList[] = [
                'id'          => (int) $r->getId(),
                'name'        => (string) $r->getName(),
                'sourceType'  => $r->getSourceType()->value,
                'level'       => (int) $r->getLevel(),
                'maxLevel'    => (int) $r->getMaxLevel(),
                'percentage'  => (float) $r->getPercentage(),
                'description' => (string) ($r->getDescription() ?? ''),
                'isActive'    => $r->isActive(),
            ];
        }

        // 4. Onglet 3 : Historique des règlements effectués (Top 25 filtrable)
        $payUser = $filters['pay_user'] ?? null;
        $payDateFrom = trim((string) ($filters['pay_from'] ?? ''));
        $payDateTo = trim((string) ($filters['pay_to'] ?? ''));
        $hasPayFilters = ($payUser instanceof User) || '' !== $payDateFrom || '' !== $payDateTo;

        $payQb = $this->em->createQueryBuilder()
            ->select('cp', 'u', 'cur')
            ->from(CommissionPayment::class, 'cp')
            ->join('cp.user', 'u')
            ->join('cp.currency', 'cur')
            ->orderBy('cp.createdAt', 'DESC')
            ->addOrderBy('cp.id', 'DESC')
            ->setMaxResults(25);

        if ($payUser instanceof User) {
            $payQb->andWhere('cp.user = :pUser')->setParameter('pUser', $payUser);
        }
        if ('' !== $payDateFrom) {
            $payQb->andWhere('cp.paidAt >= :pFrom')->setParameter('pFrom', new \DateTimeImmutable($payDateFrom . ' 00:00:00'));
        }
        if ('' !== $payDateTo) {
            $payQb->andWhere('cp.paidAt <= :pTo')->setParameter('pTo', new \DateTimeImmutable($payDateTo . ' 23:59:59'));
        }

        /** @var list<CommissionPayment> $payments */
        $payments = $payQb->getQuery()->getResult();
        $paymentsHistory = [];
        foreach ($payments as $p) {
            $paymentsHistory[] = [
                'id'        => (int) $p->getId(),
                'user_name' => $p->getUser()?->getFullName() ?? '—',
                'user_code' => (string) ($p->getUser()?->getCode() ?? ''),
                'reference' => (string) $p->getReference(),
                'method'    => (string) $p->getMethod(),
                'amount'    => (float) $p->getAmount(),
                'currency'  => (string) ($p->getCurrency()?->getCode() ?? 'USD'),
                'paidAt'    => $p->getPaidAt() ?? $p->getCreatedAt(),
                'status'    => $p->getStatus()->value,
            ];
        }

        return [
            'commission' => [
                'total' => $totalGenerated,
                'paid'  => $totalPaid,
                'toPay' => $totalToPay,
            ],
            'commissions_list' => $commissionsList,
            'rules_list'       => $rulesList,
            'payments_history' => $paymentsHistory,
            'comm_filters'     => [
                'has_active'  => $hasCommFilters,
                'source_type' => $filterSource,
                'status'      => $filterStatus,
            ],
            'pay_filters'      => [
                'has_active' => $hasPayFilters,
                'pay_from'   => $payDateFrom,
                'pay_to'     => $payDateTo,
            ],
        ];
    }

    /**
     * Approuve en masse toutes les commissions Pending ayant passé la carence de 7 jours.
     */
    public function approveEligibleNetworkCommissions(User $actor): int
    {
        $limitDate = new \DateTimeImmutable('-7 days');

        return (int) $this->em->createQueryBuilder()
            ->update(Commission::class, 'c')
            ->set('c.status', ':approved')
            ->set('c.approvedAt', ':now')
            ->set('c.approvedBy', ':actor')
            ->where('c.status = :pending')
            ->andWhere('c.createdAt <= :limitDate')
            ->setParameter('approved', CommissionStatus::Approved)
            ->setParameter('now', new \DateTimeImmutable())
            ->setParameter('actor', $actor)
            ->setParameter('pending', CommissionStatus::Pending)
            ->setParameter('limitDate', $limitDate)
            ->getQuery()
            ->execute();
    }

    /**
     * Exécute le décaissement des commissions approuvées d'un utilisateur et les solde atomiquement.
     */
    public function executeUserPayout(User $beneficiary, Currency $currency, string $method, User $actor): CommissionPayment
    {

        $managedBeneficiary = $this->em->find(User::class, (int) $beneficiary->getId()) ?? $beneficiary;
        $managedActor = $this->em->find(User::class, (int) $actor->getId()) ?? $actor;

        return $this->em->wrapInTransaction(function () use ($managedBeneficiary, $currency, $method, $managedActor): CommissionPayment {
            /** @var list<Commission> $approvedCommissions */
            $approvedCommissions = $this->em->createQueryBuilder()
                ->select('c')
                ->from(Commission::class, 'c')
                ->andWhere('c.user = :user')
                ->andWhere('c.currency = :currency')
                ->andWhere('c.status = :approved')
                ->setParameter('user', $managedBeneficiary)
                ->setParameter('currency', $currency)
                ->setParameter('approved', CommissionStatus::Approved)
                ->orderBy('c.createdAt', 'ASC')
                ->getQuery()
                ->getResult();

            if ([] === $approvedCommissions) {
                throw new \DomainException('Aucune commission approuvée à régler pour ce bénéficiaire dans cette devise.');
            }

            $totalAmount = 0.0;
            foreach ($approvedCommissions as $comm) {
                $totalAmount += (float) $comm->getAmount();
            }
            $now = new \DateTimeImmutable();
            $payment = (new CommissionPayment())
                ->setUser($managedBeneficiary)
                ->setAmount(number_format($totalAmount, 2, '.', ''))
                ->setCurrency($currency)
                ->setMethod($method)
                ->setReference($this->referenceGenerator->next(CommissionPayment::class, 'reference', 'PAY-COM'))
                ->setStatus(ProcessStatus::Success)
                ->setPaidAt($now)
                ->setCreatedBy($managedActor)
                ->setPaidBy(PaidByType::Platform)
                ->setPaidByUser($managedActor);
            $this->em->persist($payment);
            foreach ($approvedCommissions as $comm) {
                $item = (new CommissionPaymentItem())
                    ->setCommission($comm)
                    ->setCommissionPayment($payment)
                    ->setAmount((string) $comm->getAmount());
                $comm->setStatus(CommissionStatus::Paid);
                $payment->addItem($item);
                $this->em->persist($item);
            }
            $this->em->flush();

            $openSession = $this->em->getRepository(\App\Entity\PlatformCashSession::class)->findOneBy(
                ['status' => \App\Enum\CashSessionStatus::Opened],
                ['openedAt' => 'DESC']
            );

            if ($openSession instanceof \App\Entity\PlatformCashSession) {
                $op = (new \App\Entity\PlatformFinancialOperation())
                    ->setPlatformCashSession($openSession)
                    ->setOperationType(\App\Enum\PlatformOperationType::Commission)
                    ->setType(\App\Enum\FlowType::Out)
                    ->setReferenceType(\App\Enum\PlatformReferenceType::CommissionPayment)
                    ->setReferenceId((int) ($payment->getId() ?? 0))
                    ->setAmount(number_format(round($totalAmount, 2), 2, '.', ''))
                    ->setCurrency($currency)
                    ->setCreatedBy($managedActor)
                    ->setDescription(sprintf('Règlement commission %s — %s', $payment->getReference(), $managedBeneficiary->getFullName()));
                $this->em->persist($op);
            }

            $this->em->flush();

            return $payment;
        });
    }
    /**
     * Génère les commissions MLM lors d'un événement métier (Ticket, Shipment, Subscription).
     */
    public function generateCommissionsForSource(
        User $originUser,
        CommissionSourceType $sourceType,
        int $sourceId,
        float $baseAmount,
        Currency $currency
    ): void {
        if ($baseAmount <= 0.0) {
            return;
        }
        /** @var list $rules */
        $rules = $this->em->getRepository(CommissionRule::class)->findBy(
            ['sourceType' => $sourceType, 'isActive' => true],
            ['level' => 'ASC']
        );
        if ([] === $rules) {
            return;
        }
        $rulesByLevel = [];
        $maxLevel = 1;
        foreach ($rules as $rule) {
            $lvl = (int) $rule->getLevel();
            $rulesByLevel[$lvl] = $rule;
            $maxLevel = max($maxLevel, (int) $rule->getMaxLevel(), $lvl);
        }
        $currentSponsor = $originUser->getParent();
        $level = 1;
        while (null !== $currentSponsor && $level <= $maxLevel) {
            if ($currentSponsor->isActive() && isset($rulesByLevel[$level])) {
                $rule = $rulesByLevel[$level];
                $pct = (float) $rule->getPercentage();
                $commAmount = round(($baseAmount * $pct) / 100, 2);
                if ($commAmount > 0.0) {
                    $alreadyExists = $this->em->getRepository(Commission::class)->findOneBy([
                        'user'       => $currentSponsor,
                        'sourceType' => $sourceType,
                        'sourceId'   => $sourceId,
                        'level'      => $level,
                    ]);
                    if (null === $alreadyExists) {
                        $commission = (new Commission())
                            ->setUser($currentSponsor)
                            ->setSourceType($sourceType)
                            ->setSourceId($sourceId)
                            ->setLevel($level)
                            ->setPercentage(number_format($pct, 2, '.', ''))
                            ->setAmount(number_format($commAmount, 2, '.', ''))
                            ->setCurrency($currency)
                            ->setStatus(CommissionStatus::Pending)
                            ->setReference($this->referenceGenerator->next(Commission::class, 'reference', 'COM'));
                        $this->em->persist($commission);
                    }
                }
            }
            $currentSponsor = $currentSponsor->getParent();
            ++$level;
        }
        $this->em->flush();
    }


    /**
     * Génère les commissions MLM lors du paiement d'un abonnement d'agence
     * en remontant depuis Agency::getParent() (Niv.1) puis User::getParent() (Niv.2+).
     */
    public function generateCommissionsForAgencySubscription(
        \App\Entity\Agency $agency,
        Subscription $subscription,
        float $paidAmount,
        Currency $currency
    ): void {
        if ($paidAmount <= 0.0) {
            return;
        }

        $firstSponsor = $agency->getParent();
        if (null === $firstSponsor || null === $firstSponsor->getId()) {
            return;
        }

        /** @var list<CommissionRule> $rules */
        $rules = $this->em->getRepository(CommissionRule::class)->findBy(
            ['sourceType' => CommissionSourceType::Subscription, 'isActive' => true],
            ['level' => 'ASC']
        );

        if ([] === $rules) {
            return;
        }

        $rulesByLevel = [];
        $maxLevel = 1;
        foreach ($rules as $rule) {
            $lvl = (int) $rule->getLevel();
            $rulesByLevel[$lvl] = $rule;
            $maxLevel = max($maxLevel, (int) $rule->getMaxLevel(), $lvl);
        }

        $currentSponsorId = (int) $firstSponsor->getId();
        $level = 1;

        while ($currentSponsorId > 0 && $level <= $maxLevel) {
            $managedSponsor = $this->em->find(User::class, $currentSponsorId);
            if (!$managedSponsor instanceof User) {
                break;
            }

            if ($managedSponsor->isActive() && isset($rulesByLevel[$level])) {
                $rule = $rulesByLevel[$level];
                $pct = (float) $rule->getPercentage();
                $commAmount = round(($paidAmount * $pct) / 100, 2);

                if ($commAmount > 0.0) {
                    $subId = (int) ($subscription->getId() ?? 0);
                    $alreadyExists = $subId > 0
                        ? $this->em->getRepository(Commission::class)->findOneBy([
                            'user'       => $managedSponsor,
                            'sourceType' => CommissionSourceType::Subscription,
                            'sourceId'   => $subId,
                            'level'      => $level,
                        ])
                        : null;

                    if (null === $alreadyExists) {
                        $commission = (new Commission())
                            ->setUser($managedSponsor)
                            ->setSourceType(CommissionSourceType::Subscription)
                            ->setSourceId($subId)
                            ->setLevel($level)
                            ->setPercentage(number_format($pct, 2, '.', ''))
                            ->setAmount(number_format($commAmount, 2, '.', ''))
                            ->setCurrency($currency)
                            ->setStatus(CommissionStatus::Pending)
                            ->setReference($this->referenceGenerator->next(Commission::class, 'reference', 'COM'));

                        $this->em->persist($commission);
                    } elseif (CommissionStatus::Pending === $alreadyExists->getStatus()) {
                        $newTotal = round((float) $alreadyExists->getAmount() + $commAmount, 2);
                        $alreadyExists->setAmount(number_format($newTotal, 2, '.', ''));
                    }
                }
            }

            $parent = $managedSponsor->getParent();
            $currentSponsorId = null !== $parent && null !== $parent->getId() ? (int) $parent->getId() : 0;
            ++$level;
        }
    }
}
