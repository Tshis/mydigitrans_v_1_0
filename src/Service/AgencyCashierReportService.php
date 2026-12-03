<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Agency;
use App\Entity\AgencyPayment;
use App\Entity\Branch;
use App\Entity\CashSession;
use App\Entity\CashSessionBalance;
use App\Entity\Currency;
use App\Entity\CurrencyAgency;
use App\Entity\ExchangeRate;
use App\Entity\User;
use App\Enum\CashSessionStatus;
use App\Enum\PaymentStatus;
use App\Enum\PaymentType;
use Doctrine\ORM\EntityManagerInterface;

final class AgencyCashierReportService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {}

    /**
     * Audit global des caissiers sur une période (tickets, colis, volume encaissé, volume décaissé et solde net en devise de base).
     *
     * @return array<string, mixed>
     */
    public function getCashiersAuditReport(
        Agency $agency,
        ?Branch $restrictedBranch,
        string $dateFrom,
        string $dateTo,
        ?string $cashierCodeFilter
    ): array {
        $from = (\DateTimeImmutable::createFromFormat('Y-m-d', $dateFrom) ?: new \DateTimeImmutable('first day of this month'))->setTime(0, 0);
        $to = (\DateTimeImmutable::createFromFormat('Y-m-d', $dateTo) ?: new \DateTimeImmutable())->setTime(0, 0);
        $toExclusive = $to->modify('+1 day');

        $baseRel = $this->em->getRepository(CurrencyAgency::class)->findOneBy([
            'agency'   => $agency,
            'isBase'   => true,
            'isActive' => true,
        ]);
        $baseCurrency = $baseRel?->getCurrency() ?? $agency->getDefaultCurrency();
        $baseCode = (string) ($baseCurrency?->getCode() ?? 'CDF');

        $sQb = $this->em->createQueryBuilder()
            ->select('cs', 'u', 'cr', 'br')
            ->from(CashSession::class, 'cs')
            ->join('cs.openedBy', 'u')
            ->join('cs.cashRegister', 'cr')
            ->join('cr.branch', 'br')
            ->andWhere('cr.agency = :agency')
            ->andWhere('cs.openedAt >= :from')
            ->andWhere('cs.openedAt < :to')
            ->setParameter('agency', $agency)
            ->setParameter('from', $from)
            ->setParameter('to', $toExclusive)
            ->orderBy('cs.openedAt', 'DESC');

        if (null !== $restrictedBranch) {
            $sQb->andWhere('br = :branch')->setParameter('branch', $restrictedBranch);
        }

        /** @var list<CashSession> $sessions */
        $sessions = $sQb->getQuery()->getResult();

        $byCashier = [];
        $ensureCashier = function (User $user, string $branchName) use (&$byCashier): string {
            $uCode = (string) ($user->getCode() ?? $user->getId());
            if (!isset($byCashier[$uCode])) {
                $byCashier[$uCode] = [
                    'code'             => $uCode,
                    'cashierCode'      => $uCode,
                    'cashierName'      => (string) $user->getFullName(),
                    'branchName'       => $branchName,
                    'ticketsCount'     => 0,
                    'shipmentsCount'   => 0,
                    'encashedByCur'    => [],
                    'disbursedByCur'   => [],
                    'sessionStatus'    => 'closed',
                ];
            }

            return $uCode;
        };

        foreach ($sessions as $cs) {
            $user = $cs->getOpenedBy();
            if (!$user instanceof User) {
                continue;
            }
            $uCode = $ensureCashier($user, (string) ($cs->getCashRegister()?->getBranch()?->getName() ?? '-'));
            if (CashSessionStatus::Opened === $cs->getStatus()) {
                $byCashier[$uCode]['sessionStatus'] = 'opened';
            }
        }

        // 1. Volume Encaissé (Paiements Confirmed + Refunded)
        $pQb = $this->em->createQueryBuilder()
            ->select('p', 'c', 'cb')
            ->from(AgencyPayment::class, 'p')
            ->join('p.currency', 'c')
            ->join('p.createdBy', 'cb')
            ->andWhere('p.agency = :agency')
            ->andWhere('p.status IN (:statuses)')
            ->andWhere('p.createdAt >= :from')
            ->andWhere('p.createdAt < :to')
            ->setParameter('agency', $agency)
            ->setParameter('statuses', [PaymentStatus::Confirmed->value, PaymentStatus::Refunded->value])
            ->setParameter('from', $from)
            ->setParameter('to', $toExclusive);

        if (null !== $restrictedBranch) {
            $pQb->andWhere('p.branch = :branch')->setParameter('branch', $restrictedBranch);
        }

        /** @var list<AgencyPayment> $payments */
        $payments = $pQb->getQuery()->getResult();
        foreach ($payments as $pay) {
            $cb = $pay->getCreatedBy();
            if (!$cb instanceof User) {
                continue;
            }
            $uCode = $ensureCashier($cb, (string) ($pay->getBranch()?->getName() ?? '-'));
            if (PaymentType::Shipment === $pay->getType()) {
                ++$byCashier[$uCode]['shipmentsCount'];
            } else {
                ++$byCashier[$uCode]['ticketsCount'];
            }
            $curCode = (string) $pay->getCurrency()?->getCode();
            $byCashier[$uCode]['encashedByCur'][$curCode] = ($byCashier[$uCode]['encashedByCur'][$curCode] ?? 0.0) + (float) $pay->getAmount();
        }

        // 2. Volume Décaissé (Dépenses guichet Paid + Remboursements Refund)
        $eQb = $this->em->createQueryBuilder()
            ->select('e', 'c', 'cb', 'br')
            ->from(\App\Entity\Expense::class, 'e')
            ->join('e.currency', 'c')
            ->join('e.createdBy', 'cb')
            ->join('e.branch', 'br')
            ->andWhere('e.agency = :agency')
            ->andWhere('e.status = :paid')
            ->andWhere('e.cashRegister IS NOT NULL')
            ->andWhere('e.createdAt >= :from')
            ->andWhere('e.createdAt < :to')
            ->setParameter('agency', $agency)
            ->setParameter('paid', \App\Enum\ExpenseStatus::Paid->value)
            ->setParameter('from', $from)
            ->setParameter('to', $toExclusive);

        if (null !== $restrictedBranch) {
            $eQb->andWhere('e.branch = :branch')->setParameter('branch', $restrictedBranch);
        }

        /** @var list<\App\Entity\Expense> $expenses */
        $expenses = $eQb->getQuery()->getResult();
        foreach ($expenses as $exp) {
            $cb = $exp->getCreatedBy();
            if (!$cb instanceof User) {
                continue;
            }
            $uCode = $ensureCashier($cb, (string) ($exp->getBranch()?->getName() ?? '-'));
            $curCode = (string) $exp->getCurrency()?->getCode();
            $byCashier[$uCode]['disbursedByCur'][$curCode] = ($byCashier[$uCode]['disbursedByCur'][$curCode] ?? 0.0) + (float) $exp->getAmount();
        }

        $rQb = $this->em->createQueryBuilder()
            ->select('rf', 'c', 'cb', 'p', 'br')
            ->from(\App\Entity\Refund::class, 'rf')
            ->join('rf.currency', 'c')
            ->join('rf.createdBy', 'cb')
            ->join('rf.payment', 'p')
            ->leftJoin('p.branch', 'br')
            ->andWhere('rf.agency = :agency')
            ->andWhere('rf.createdAt >= :from')
            ->andWhere('rf.createdAt < :to')
            ->setParameter('agency', $agency)
            ->setParameter('from', $from)
            ->setParameter('to', $toExclusive);

        if (null !== $restrictedBranch) {
            $rQb->andWhere('p.branch = :branch')->setParameter('branch', $restrictedBranch);
        }

        /** @var list<\App\Entity\Refund> $refunds */
        $refunds = $rQb->getQuery()->getResult();
        foreach ($refunds as $rf) {
            $cb = $rf->getCreatedBy();
            if (!$cb instanceof User) {
                continue;
            }
            $uCode = $ensureCashier($cb, (string) ($rf->getPayment()?->getBranch()?->getName() ?? '-'));
            $curCode = (string) $rf->getCurrency()?->getCode();
            $byCashier[$uCode]['disbursedByCur'][$curCode] = ($byCashier[$uCode]['disbursedByCur'][$curCode] ?? 0.0) + (float) $rf->getAmount();
        }

        $now = new \DateTimeImmutable();
        $matrix = [];
        foreach ($byCashier as $uCode => $item) {
            if (null !== $cashierCodeFilter && '' !== $cashierCodeFilter && $uCode !== $cashierCodeFilter) {
                continue;
            }

            $encashedInBase = 0.0;
            foreach ($item['encashedByCur'] as $cur => $val) {
                $rate = $this->resolveRateToBaseByCode($agency, (string) $cur, $baseCurrency, $now);
                $encashedInBase += ((float) $val * $rate);
            }

            $disbursedInBase = 0.0;
            foreach ($item['disbursedByCur'] as $cur => $val) {
                $rate = $this->resolveRateToBaseByCode($agency, (string) $cur, $baseCurrency, $now);
                $disbursedInBase += ((float) $val * $rate);
            }

            $netInBase = $encashedInBase - $disbursedInBase;

            $item['total_amount']     = [['amount' => round($encashedInBase, 2), 'currency' => $baseCode]];
            $item['disbursed_amount'] = [['amount' => round($disbursedInBase, 2), 'currency' => $baseCode]];
            $item['net_amount']       = [['amount' => round($netInBase, 2), 'currency' => $baseCode]];
            $matrix[] = $item;
        }

        return [
            'date_from'       => $from->format('Y-m-d'),
            'date_to'         => $to->format('Y-m-d'),
            'current_cashier' => $cashierCodeFilter ?? '',
            'cashier_matrix'  => $matrix,
        ];
    }


    /**
     * Journal détaillé des sessions d'un caissier donné, consolidé dans la devise de base de l'agence.
     *
     * @return array<string, mixed>
     */
    public function getSingleCashierReport(
        Agency $agency,
        string $cashierCode,
        string $dateFrom,
        string $dateTo
    ): array {
        $from = (\DateTimeImmutable::createFromFormat('Y-m-d', $dateFrom) ?: new \DateTimeImmutable('first day of this month'))->setTime(0, 0);
        $to = (\DateTimeImmutable::createFromFormat('Y-m-d', $dateTo) ?: new \DateTimeImmutable())->setTime(0, 0);
        $toExclusive = $to->modify('+1 day');

        $baseRel = $this->em->getRepository(CurrencyAgency::class)->findOneBy([
            'agency'   => $agency,
            'isBase'   => true,
            'isActive' => true,
        ]);
        $baseCurrency = $baseRel?->getCurrency() ?? $agency->getDefaultCurrency();
        $baseCode = (string) ($baseCurrency?->getCode() ?? 'CDF');

        $cashierUser = $this->em->getRepository(User::class)->findOneBy([
            'agency' => $agency,
            'code'   => $cashierCode,
        ]);

        if (!$cashierUser instanceof User && ctype_digit($cashierCode)) {
            $cashierUser = $this->em->getRepository(User::class)->findOneBy([
                'agency' => $agency,
                'id'     => (int) $cashierCode,
            ]);
        }

        $rows = [];
        if ($cashierUser instanceof User) {
            /** @var list<CashSession> $sessions */
            $sessions = $this->em->createQueryBuilder()
                ->select('cs', 'cr')
                ->from(CashSession::class, 'cs')
                ->join('cs.cashRegister', 'cr')
                ->andWhere('cr.agency = :agency')
                ->andWhere('cs.openedBy = :user')
                ->andWhere('cs.openedAt >= :from')
                ->andWhere('cs.openedAt < :to')
                ->setParameter('agency', $agency)
                ->setParameter('user', $cashierUser)
                ->setParameter('from', $from)
                ->setParameter('to', $toExclusive)
                ->orderBy('cs.openedAt', 'DESC')
                ->getQuery()
                ->getResult();

            foreach ($sessions as $cs) {
                $expectedBase = 0.0;
                $receivedBase = 0.0;
                $at = $cs->getClosedAt() ?? $cs->getOpenedAt() ?? new \DateTimeImmutable();

                /** @var CashSessionBalance $bal */
                foreach ($cs->getBalances() as $bal) {
                    $exp = (float) ($bal->getClosingBalanceExpected() ?? $bal->getOpeningBalanceExpected() ?? 0.0);
                    $rec = (float) ($bal->getClosingBalanceDeclared() ?? 0.0);
                    if ($exp <= 0.0 && $rec <= 0.0) {
                        continue;
                    }
                    $curCode = (string) $bal->getCurrency()?->getCode();
                    $rate = $this->resolveRateToBaseByCode($agency, $curCode, $baseCurrency, $at);
                    $expectedBase += ($exp * $rate);
                    $receivedBase += ($rec * $rate);
                }

                $rows[] = [
                    'id'          => (int) $cs->getId(),
                    'code'        => $cs->getCode() ?? sprintf('SES-%s-%s', $cs->getOpenedAt()?->format('ym') ?? date('ym'), strtoupper(substr(hash('crc32b', 'ses-' . $cs->getId()), 0, 6))),
                    'currency'    => $baseCode,
                    'openedAt'    => $cs->getOpenedAt(),
                    'closedAt'    => $cs->getClosedAt(),
                    'expected'    => round($expectedBase, 2),
                    'received'    => round($receivedBase, 2),

                    'status'      => CashSessionStatus::Closed === $cs->getStatus() ? 'closed' : 'opened',
                    'statusLabel' => match ($cs->getStatus()) {
                        CashSessionStatus::Opened         => 'Ouverte',
                        CashSessionStatus::ClosingPending => 'Attente Arbitrage',
                        CashSessionStatus::Closed         => 'Fermée',
                    },
                ];
            }
        }
        return [
            'date_from' => $from->format('Y-m-d'),
            'date_to'   => $to->format('Y-m-d'),
            'cashier'   => [
                'name'     => $cashierUser?->getFullName() ?? 'Agent inconnu',
                'code'     => $cashierCode,
                'sessions' => $rows,
            ],
        ];
    }

    private function resolveRateToBaseByCode(Agency $agency, string $fromCode, ?Currency $baseCurrency, \DateTimeImmutable $at): float
    {
        if (null === $baseCurrency || strtoupper($fromCode) === strtoupper((string) $baseCurrency->getCode())) {
            return 1.0;
        }
        $fromCur = $this->em->getRepository(Currency::class)->findOneBy(['code' => strtoupper($fromCode)]);
        if (!$fromCur instanceof Currency) {
            return 1.0;
        }
        $row = $this->em->createQueryBuilder()
            ->select('er.rate')
            ->from(ExchangeRate::class, 'er')
            ->andWhere('er.agency = :agency')
            ->andWhere('er.baseCurrency = :from')
            ->andWhere('er.targetCurrency = :to')
            ->andWhere('er.effectiveFrom <= :at')
            ->setParameter('agency', $agency)
            ->setParameter('from', $fromCur)
            ->setParameter('to', $baseCurrency)
            ->setParameter('at', $at)
            ->orderBy('er.effectiveFrom', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
        return (null !== $row && (float) $row['rate'] > 0.0) ? (float) $row['rate'] : 1.0;
    }
}
