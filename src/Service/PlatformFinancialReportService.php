<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\PlatformFinancialOperation;
use App\Enum\FlowType;
use App\Enum\PlatformOperationType;
use Doctrine\ORM\EntityManagerInterface;

final class PlatformFinancialReportService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {}

    /**
     * Compile la synthèse financière et l'évolution chronologique jour par jour du SaaS.
     *
     * @return array{
     *     start_date: \DateTimeImmutable,
     *     end_date: \DateTimeImmutable,
     *     summary: array{
     *         total_subscriptions: float,
     *         total_fees: float,
     *         total_expenses: float,
     *         total_mlm_payouts: float,
     *         net_result: float
     *     },
     *     timeline_records: list<array{
     *         date: \DateTimeImmutable,
     *         date_iso: string,
     *         subscriptions: float,
     *         fees: float,
     *         expenses: float,
     *         net: float
     *     }>
     * }
     */
    public function buildFinanceReport(\DateTimeImmutable $startDate, \DateTimeImmutable $endDate): array
    {
        $from = $startDate->setTime(0, 0, 0);
        $to = $endDate->setTime(23, 59, 59);

        /** @var list<PlatformFinancialOperation> $operations */
        $operations = $this->em->createQueryBuilder()
            ->select('op')
            ->from(PlatformFinancialOperation::class, 'op')
            ->andWhere('op.createdAt >= :from')
            ->andWhere('op.createdAt <= :to')
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->orderBy('op.createdAt', 'ASC')
            ->getQuery()
            ->getResult();

        $totalSubscriptions = 0.0;
        $totalFees = 0.0;
        $totalExpenses = 0.0;
        $totalMlmPayouts = 0.0;

        /** @var array<string, array{date: \DateTimeImmutable, date_iso: string, subscriptions: float, fees: float, expenses: float, net: float}> $dailyMap */
        $dailyMap = [];

        foreach ($operations as $op) {
            $createdAt = $op->getCreatedAt() ?? $from;
            $dayKey = $createdAt->format('Y-m-d');

            if (!isset($dailyMap[$dayKey])) {
                $dailyMap[$dayKey] = [
                    'date'          => $createdAt->setTime(0, 0, 0),
                    'date_iso'      => $dayKey,
                    'subscriptions' => 0.0,
                    'fees'          => 0.0,
                    'expenses'      => 0.0,
                    'net'           => 0.0,
                ];
            }

            $amt = round((float) $op->getAmount(), 2);
            $flow = $op->getType();
            $nature = $op->getOperationType();

            if (FlowType::In === $flow) {
                if (PlatformOperationType::SubscriptionPayment === $nature) {
                    $totalSubscriptions += $amt;
                    $dailyMap[$dayKey]['subscriptions'] += $amt;
                } else {
                    // Redevances trafic / encaissements annexes
                    $totalFees += $amt;
                    $dailyMap[$dayKey]['fees'] += $amt;
                }
            } else {
                if (PlatformOperationType::Commission === $nature) {
                    $totalMlmPayouts += $amt;
                }
                $totalExpenses += $amt;
                $dailyMap[$dayKey]['expenses'] += $amt;
            }
        }

        $timelineRecords = [];
        foreach ($dailyMap as $row) {
            $row['subscriptions'] = round($row['subscriptions'], 2);
            $row['fees'] = round($row['fees'], 2);
            $row['expenses'] = round($row['expenses'], 2);
            $row['net'] = round($row['subscriptions'] + $row['fees'] - $row['expenses'], 2);
            $timelineRecords[] = $row;
        }

        $totalSubscriptions = round($totalSubscriptions, 2);
        $totalFees = round($totalFees, 2);
        $totalExpenses = round($totalExpenses, 2);
        $totalMlmPayouts = round($totalMlmPayouts, 2);

        usort($timelineRecords, static fn(array $a, array $b): int => strcmp($b['date_iso'], $a['date_iso']));

        return [
            'start_date' => $from,
            'end_date'   => $to,
            'summary'    => [
                'total_subscriptions' => $totalSubscriptions,
                'total_fees'          => $totalFees,
                'total_expenses'      => $totalExpenses,
                'total_mlm_payouts'   => $totalMlmPayouts,
                'net_result'          => round($totalSubscriptions + $totalFees - $totalExpenses, 2),
            ],
            'timeline_records' => $timelineRecords,
        ];
    }
}
