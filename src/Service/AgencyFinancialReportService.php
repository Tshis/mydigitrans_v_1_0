<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Agency;
use App\Entity\AgencyPayment;
use App\Entity\Branch;
use App\Entity\CashSession;
use App\Entity\Currency;
use App\Entity\CurrencyAgency;
use App\Entity\ExchangeRate;
use App\Entity\Expense;
use App\Entity\Refund;
use App\Enum\BranchStatus;
use App\Enum\CashSessionStatus;
use App\Enum\ExpenseStatus;
use App\Enum\PaymentStatus;
use App\Enum\PaymentType;
use Doctrine\ORM\EntityManagerInterface;

final class AgencyFinancialReportService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {}

    /**
     * Ventilation financière journalière par succursale (Recettes Billets, Colis, Dépenses/Remboursements & Marge en devise de base).
     *
     * @return array<string, mixed>
     */
    public function getConsolidationReport(
        Agency $agency,
        ?Branch $restrictedBranch,
        string $dateFrom,
        string $dateTo,
        ?string $branchCodeFilter
    ): array {
        $from = (\DateTimeImmutable::createFromFormat('Y-m-d', $dateFrom) ?: new \DateTimeImmutable('first day of this month'))->setTime(0, 0);
        $to = (\DateTimeImmutable::createFromFormat('Y-m-d', $dateTo) ?: new \DateTimeImmutable())->setTime(0, 0);
        $toExclusive = $to->modify('+1 day');

        $branches = null !== $restrictedBranch
            ? [$restrictedBranch]
            : $this->em->getRepository(Branch::class)->findBy(
                ['agency' => $agency, 'status' => BranchStatus::Opened],
                ['name' => 'ASC']
            );

        $branchesList = [];
        $selectedBranch = $restrictedBranch;
        foreach ($branches as $br) {
            $branchesList[] = [
                'code' => (string) $br->getCode(),
                'name' => (string) $br->getName(),
            ];
            if (null === $restrictedBranch && null !== $branchCodeFilter && '' !== $branchCodeFilter && $br->getCode() === $branchCodeFilter) {
                $selectedBranch = $br;
            }
        }

        $baseRel = $this->em->getRepository(CurrencyAgency::class)->findOneBy([
            'agency'   => $agency,
            'isBase'   => true,
            'isActive' => true,
        ]);
        $baseCurrency = $baseRel?->getCurrency() ?? $agency->getDefaultCurrency();
        $baseCode = (string) ($baseCurrency?->getCode() ?? 'CDF');

        /** @var list<CurrencyAgency> $activeRel */
        $activeRel = $this->em->getRepository(CurrencyAgency::class)->findBy([
            'agency'   => $agency,
            'isActive' => true,
        ]);
        $activeCodes = array_values(array_unique(array_map(
            static fn(CurrencyAgency $ca): string => (string) ($ca->getCurrency()?->getCode() ?? $baseCode),
            $activeRel
        )));
        if ([] === $activeCodes) {
            $activeCodes = [$baseCode];
        }

        $matrix = [];
        $ensureSlot = function (string $dateKey, ?Branch $br) use (&$matrix, $activeCodes): string {
            $bId = $br?->getId() ?? 0;
            $key = $dateKey . '|' . $bId;
            if (!isset($matrix[$key])) {
                $zeroMap = [];
                foreach ($activeCodes as $c) {
                    $zeroMap[$c] = 0.0;
                }
                $matrix[$key] = [
                    'date'        => new \DateTimeImmutable($dateKey),
                    'branchId'    => $bId,
                    'branchCode'  => (string) ($br?->getCode() ?? 'SIEGE'),
                    'branchName'  => (string) ($br?->getName() ?? 'Siège Central'),
                    'ticketByCur' => $zeroMap,
                    'cargoByCur'  => $zeroMap,
                    'expByCur'    => $zeroMap,
                ];
            }

            return $key;
        };

        // 1. Paiements encaissés (Billets + Colis)
        $pQb = $this->em->createQueryBuilder()
            ->select('p', 'c', 'br')
            ->from(AgencyPayment::class, 'p')
            ->join('p.currency', 'c')
            ->leftJoin('p.branch', 'br')
            ->andWhere('p.agency = :agency')
            ->andWhere('p.status IN (:statuses)')
            ->andWhere('p.createdAt >= :from')
            ->andWhere('p.createdAt < :to')
            ->setParameter('agency', $agency)
            ->setParameter('statuses', [PaymentStatus::Confirmed->value, PaymentStatus::Refunded->value])
            ->setParameter('from', $from)
            ->setParameter('to', $toExclusive);

        if (null !== $selectedBranch) {
            $pQb->andWhere('p.branch = :branch')->setParameter('branch', $selectedBranch);
        }

        /** @var list<AgencyPayment> $payments */
        $payments = $pQb->getQuery()->getResult();
        foreach ($payments as $pay) {
            $dt = $pay->getCreatedAt();
            if (null === $dt) {
                continue;
            }
            $slotKey = $ensureSlot($dt->format('Y-m-d'), $pay->getBranch());
            $code = (string) $pay->getCurrency()?->getCode();
            $amt = (float) $pay->getAmount();

            if (PaymentType::Shipment === $pay->getType()) {
                $matrix[$slotKey]['cargoByCur'][$code] = ($matrix[$slotKey]['cargoByCur'][$code] ?? 0.0) + $amt;
            } else {
                $matrix[$slotKey]['ticketByCur'][$code] = ($matrix[$slotKey]['ticketByCur'][$code] ?? 0.0) + $amt;
            }
        }

        // 2. Dépenses payées
        $eQb = $this->em->createQueryBuilder()
            ->select('e', 'c', 'br')
            ->from(Expense::class, 'e')
            ->join('e.currency', 'c')
            ->join('e.branch', 'br')
            ->andWhere('e.agency = :agency')
            ->andWhere('e.status = :paid')
            ->andWhere('e.createdAt >= :from')
            ->andWhere('e.createdAt < :to')
            ->setParameter('agency', $agency)
            ->setParameter('paid', ExpenseStatus::Paid->value)
            ->setParameter('from', $from)
            ->setParameter('to', $toExclusive);

        if (null !== $selectedBranch) {
            $eQb->andWhere('e.branch = :branch')->setParameter('branch', $selectedBranch);
        }

        /** @var list<Expense> $expenses */
        $expenses = $eQb->getQuery()->getResult();
        foreach ($expenses as $exp) {
            $dt = $exp->getCreatedAt();
            if (null === $dt) {
                continue;
            }
            $slotKey = $ensureSlot($dt->format('Y-m-d'), $exp->getBranch());
            $code = (string) $exp->getCurrency()?->getCode();
            $matrix[$slotKey]['expByCur'][$code] = ($matrix[$slotKey]['expByCur'][$code] ?? 0.0) + (float) $exp->getAmount();
        }

        // 3. Remboursements effectués
        $rQb = $this->em->createQueryBuilder()
            ->select('rf', 'c', 'p', 'br')
            ->from(Refund::class, 'rf')
            ->join('rf.currency', 'c')
            ->join('rf.payment', 'p')
            ->leftJoin('p.branch', 'br')
            ->andWhere('rf.agency = :agency')
            ->andWhere('rf.createdAt >= :from')
            ->andWhere('rf.createdAt < :to')
            ->setParameter('agency', $agency)
            ->setParameter('from', $from)
            ->setParameter('to', $toExclusive);

        if (null !== $selectedBranch) {
            $rQb->andWhere('p.branch = :branch')->setParameter('branch', $selectedBranch);
        }

        /** @var list<Refund> $refunds */
        $refunds = $rQb->getQuery()->getResult();
        foreach ($refunds as $rf) {
            $dt = $rf->getCreatedAt();
            if (null === $dt) {
                continue;
            }
            $slotKey = $ensureSlot($dt->format('Y-m-d'), $rf->getPayment()?->getBranch());
            $code = (string) $rf->getCurrency()?->getCode();
            $matrix[$slotKey]['expByCur'][$code] = ($matrix[$slotKey]['expByCur'][$code] ?? 0.0) + (float) $rf->getAmount();
        }

        // 4. Vérifier l'état des caisses du jour
        $openSessions = $this->em->createQueryBuilder()
            ->select('cs', 'cr', 'br')
            ->from(CashSession::class, 'cs')
            ->join('cs.cashRegister', 'cr')
            ->join('cr.branch', 'br')
            ->andWhere('cr.agency = :agency')
            ->andWhere('cs.status = :opened')
            ->setParameter('agency', $agency)
            ->setParameter('opened', CashSessionStatus::Opened->value)
            ->getQuery()
            ->getResult();

        $openKeys = [];
        foreach ($openSessions as $os) {
            if ($os instanceof CashSession && null !== $os->getOpenedAt()) {
                $openKeys[$os->getOpenedAt()->format('Y-m-d') . '|' . (int) $os->getCashRegister()?->getBranch()?->getId()] = true;
            }
        }

        krsort($matrix);

        $reportMatrix = [];
        foreach ($matrix as $slotKey => $slot) {
            $ticketBase = 0.0;
            $cargoBase = 0.0;
            $expenseBase = 0.0;

            foreach ($activeCodes as $code) {
                $tAmt = round($slot['ticketByCur'][$code] ?? 0.0, 2);
                $cAmt = round($slot['cargoByCur'][$code] ?? 0.0, 2);
                $eAmt = round($slot['expByCur'][$code] ?? 0.0, 2);

                $rate = $this->resolveRateToBaseByCode($agency, $code, $baseCurrency, $slot['date']);
                $ticketBase += ($tAmt * $rate);
                $cargoBase += ($cAmt * $rate);
                $expenseBase += ($eAmt * $rate);
            }

            $netBase = $ticketBase + $cargoBase - $expenseBase;
            $isStillOpen = isset($openKeys[$slotKey]);

            $reportMatrix[] = [
                'date'             => $slot['date'],
                'branchCode'       => $slot['branchCode'],
                'branchName'       => $slot['branchName'],
                'ticketRevenue'    => [['amount' => round($ticketBase, 2), 'currency' => $baseCode]],
                'cargoRevenue'     => [['amount' => round($cargoBase, 2), 'currency' => $baseCode]],
                'expenseRevenue'   => [['amount' => round($expenseBase, 2), 'currency' => $baseCode]],
                'margeRevenue'     => [['amount' => round($netBase, 2), 'currency' => $baseCode]],
                'auditStatus'      => $isStillOpen ? 'pending' : 'verified',
                'auditStatusLabel' => $isStillOpen ? 'Caisse Ouverte' : 'Validé',
            ];
        }

        return [
            'date_from'      => $from->format('Y-m-d'),
            'date_to'        => $to->format('Y-m-d'),
            'branches_list'  => $branchesList,
            'current_branch' => $selectedBranch?->getCode() ?? '',
            'report_matrix'  => $reportMatrix,
        ];
    }
    /**
     * Journal détaillé des opérations d'une journée pour une succursale donnée.
     *
     * @return array<string, mixed>
     */
    public function getDayDetails(Agency $agency, string $dateStr, string $branchCode): array
    {
        $selectedDate = (\DateTimeImmutable::createFromFormat('Y-m-d', $dateStr) ?: new \DateTimeImmutable())->setTime(0, 0);
        $nextDay = $selectedDate->modify('+1 day');
        $branch = null;
        if ('' !== $branchCode && 'SIEGE' !== $branchCode) {
            $branch = $this->em->getRepository(Branch::class)->findOneBy([
                'agency' => $agency,
                'code'   => $branchCode,
            ]);
        }
        $pQb = $this->em->createQueryBuilder()
            ->select('p', 'c', 'cb')
            ->from(AgencyPayment::class, 'p')
            ->join('p.currency', 'c')
            ->leftJoin('p.createdBy', 'cb')
            ->andWhere('p.agency = :agency')
            ->andWhere('p.status IN (:statuses)')
            ->andWhere('p.createdAt >= :start')
            ->andWhere('p.createdAt < :end')
            ->setParameter('agency', $agency)
            ->setParameter('statuses', [PaymentStatus::Confirmed->value, PaymentStatus::Refunded->value])
            ->setParameter('start', $selectedDate)
            ->setParameter('end', $nextDay)
            ->orderBy('p.createdAt', 'ASC');
        if (null !== $branch) {
            $pQb->andWhere('p.branch = :branch')->setParameter('branch', $branch);
        }
        $transactions = [];
        /** @var list $payments */
        $payments = $pQb->getQuery()->getResult();
        foreach ($payments as $pay) {
            $isCargo = PaymentType::Shipment === $pay->getType();
            $transactions[] = [
                'time'      => $pay->getCreatedAt()?->format('H:i') ?? '-',
                'reference' => $pay->getCode() ?? sprintf('PAY-%s-%s', $pay->getCreatedAt()?->format('ym') ?? date('ym'), strtoupper(substr(hash('crc32b', 'pay-' . $pay->getId()), 0, 6))),
                'type'      => $isCargo ? 'cargo' : 'ticket',
                'label'     => $isCargo ? 'Encaissement Colis Fret' : 'Encaissement Billetterie',
                'details'   => sprintf('Dossier #%s (%s)', $pay->getReference(), strtoupper($pay->getPaymentMethod()->value)),
                'cashier'   => (string) ($pay->getCreatedBy()?->getFullName() ?? 'Système / En ligne'),
                'amount'    => (float) $pay->getAmount(),
                'currency'  => (string) $pay->getCurrency()?->getCode(),
            ];
        }
        return [
            'selected_date'  => $selectedDate,
            'current_branch' => $branch?->getName() ?? $branchCode,
            'transactions'   => $transactions,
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
