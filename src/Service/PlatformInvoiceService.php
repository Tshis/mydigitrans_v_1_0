<?php

declare(strict_types=1);

namespace App\Service;


use App\Entity\Invoice;
use App\Entity\PlatformFee;
use App\Entity\PlatformFeeRule;
use App\Entity\SubscriptionPayment;
use App\Enum\InvoiceStatus;
use App\Enum\InvoiceType;
use Doctrine\ORM\EntityManagerInterface;

final class PlatformInvoiceService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {}

    /**
     * @return array{
     *     invoice_stats: array{paid_total: float, issued_total: float, overdue_total: float},
     *     global_invoices_list: list<array<string, mixed>>,
     *     fee_rules_list: list<array<string, mixed>>
     * }
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function getOverview(array $filters = []): array
    {
        // 1. KPIs globaux calculés par agrégation SQL (sans charger toute la table)
        $fromFilter = trim((string) ($filters['from'] ?? ''));
        $toFilter = trim((string) ($filters['to'] ?? ''));

        $now = new \DateTimeImmutable();
        $paidFrom = '' !== $fromFilter
            ? new \DateTimeImmutable($fromFilter . ' 00:00:00')
            : $now->modify('first day of this month')->setTime(0, 0, 0);
        $paidTo = '' !== $toFilter
            ? new \DateTimeImmutable($toFilter . ' 23:59:59')
            : $now->modify('first day of next month')->setTime(0, 0, 0);

        $paidQb = $this->em->createQueryBuilder()
            ->select('COALESCE(SUM(i.total - i.balanceDue), 0)')
            ->from(Invoice::class, 'i')
            ->andWhere('i.status <> :cancelled')
            ->andWhere('i.issuedAt >= :paidFrom')
            ->andWhere('i.issuedAt <= :paidTo')
            ->setParameter('cancelled', InvoiceStatus::Cancelled)
            ->setParameter('paidFrom', $paidFrom)
            ->setParameter('paidTo', $paidTo);

        if (($filters['agency'] ?? null) instanceof \App\Entity\Agency) {
            $paidQb->andWhere('i.agency = :paidAgency')->setParameter('paidAgency', $filters['agency']);
        }

        $paidTotal = (float) ($paidQb->getQuery()->getSingleScalarResult() ?? 0);


        $issuedTotal = (float) ($this->em->createQueryBuilder()
            ->select('COALESCE(SUM(i.balanceDue), 0)')
            ->from(Invoice::class, 'i')
            ->andWhere('i.status IN (:openStatuses)')
            ->setParameter('openStatuses', [InvoiceStatus::Issued, InvoiceStatus::Draft])
            ->getQuery()
            ->getSingleScalarResult() ?? 0);


        $overdueTotal = (float) ($this->em->createQueryBuilder()
            ->select('COALESCE(SUM(i.balanceDue), 0)')
            ->from(Invoice::class, 'i')
            ->andWhere('i.status = :overdue')
            ->setParameter('overdue', InvoiceStatus::Overdue)
            ->getQuery()
            ->getSingleScalarResult() ?? 0);

        // 2. Registre des Factures (Top 25 filtrable)
        $agencyFilter = $filters['agency'] ?? null;
        $statusFilter = trim((string) ($filters['status'] ?? ''));
        $typeFilter = trim((string) ($filters['type'] ?? ''));
        $fromFilter = trim((string) ($filters['from'] ?? ''));
        $toFilter = trim((string) ($filters['to'] ?? ''));
        $hasFilters = ($agencyFilter instanceof \App\Entity\Agency) || '' !== $statusFilter || '' !== $typeFilter || '' !== $fromFilter || '' !== $toFilter;

        $qb = $this->em->createQueryBuilder()
            ->select('i', 'a', 'c')
            ->from(Invoice::class, 'i')
            ->join('i.agency', 'a')
            ->join('i.currency', 'c')
            ->orderBy('i.issuedAt', 'DESC')
            ->addOrderBy('i.id', 'DESC')
            ->setMaxResults(25);

        if ($agencyFilter instanceof \App\Entity\Agency) {
            $qb->andWhere('i.agency = :agency')->setParameter('agency', $agencyFilter);
        }
        if ('' !== $statusFilter && null !== ($enumStatus = InvoiceStatus::tryFrom($statusFilter))) {
            $qb->andWhere('i.status = :status')->setParameter('status', $enumStatus);
        }
        if ('' !== $typeFilter && null !== ($enumType = InvoiceType::tryFrom($typeFilter))) {
            $qb->andWhere('i.type = :type')->setParameter('type', $enumType);
        }
        if ('' !== $fromFilter) {
            $qb->andWhere('i.issuedAt >= :from')->setParameter('from', new \DateTimeImmutable($fromFilter . ' 00:00:00'));
        }
        if ('' !== $toFilter) {
            $qb->andWhere('i.issuedAt <= :to')->setParameter('to', new \DateTimeImmutable($toFilter . ' 23:59:59'));
        }

        /** @var list<Invoice> $invoices */
        $invoices = $qb->getQuery()->getResult();
        $globalList = [];

        foreach ($invoices as $inv) {
            $globalList[] = [
                'id'            => (int) $inv->getId(),
                'invoiceNumber' => (string) $inv->getInvoiceNumber(),
                'agency_name'   => (string) $inv->getAgency()?->getName(),
                'agency_code'   => (string) $inv->getAgency()?->getCode(),
                'agency_phone'  => (string) ($inv->getAgency()?->getPhone() ?? ''),
                'type'          => $inv->getType()->value,
                'currency'      => (string) $inv->getCurrency()?->getCode(),
                'status'        => $inv->getStatus()->value,
                'issuedAt'      => $inv->getIssuedAt() ?? $inv->getCreatedAt(),
                'periodStart'   => $inv->getPeriodStart(),
                'periodEnd'     => $inv->getPeriodEnd(),
                'total'         => (float) $inv->getTotal(),
                'balanceDue'    => (float) $inv->getBalanceDue(),
            ];
        }


        /** @var list<PlatformFeeRule> $rules */
        $rules = $this->em->createQueryBuilder()
            ->select('r', 'a', 'c')
            ->from(PlatformFeeRule::class, 'r')
            ->leftJoin('r.agency', 'a')
            ->leftJoin('r.currency', 'c')
            ->orderBy('r.id', 'ASC')
            ->getQuery()
            ->getResult();

        $rulesList = [];
        foreach ($rules as $rule) {
            $rulesList[] = [
                'id'          => (int) $rule->getId(),
                'sourceType'  => $rule->getSourceType()->value,
                'feeType'     => $rule->getFeeType()->value,
                'value'       => (float) $rule->getValue(),
                'currency'    => $rule->getCurrency()?->getCode(),
                'agency_name' => $rule->getAgency()?->getName(),
                'isActive'    => $rule->isActive(),
            ];
        }

        return [
            'invoice_stats' => [
                'paid_total'    => $paidTotal,
                'issued_total'  => $issuedTotal,
                'overdue_total' => $overdueTotal,
            ],
            'global_invoices_list' => $globalList,
            'fee_rules_list'       => $rulesList,
            'filters'              => [
                'has_active' => $hasFilters,
                'status'     => $statusFilter,
                'type'       => $typeFilter,
                'from'       => $fromFilter,
                'to'         => $toFilter,
            ],
        ];
    }


    /**
     * Détail complet d'une facture (ventilation PlatformFee + paiements SubscriptionPayment liés).
     *
     * @return array<string, mixed>
     */
    public function getInvoiceDetail(Invoice $invoice): array
    {
        $agency = $invoice->getAgency();

        /** @var list<PlatformFee> $fees */
        $fees = $this->em->getRepository(PlatformFee::class)->findBy(
            ['invoice' => $invoice],
            ['createdAt' => 'ASC', 'id' => 'ASC']
        );

        $feesBreakdown = [];
        $feesSum = 0.0;
        foreach ($fees as $fee) {
            $amt = (float) $fee->getAmount();
            $feesSum += $amt;
            $feesBreakdown[] = [
                'id'         => (int) $fee->getId(),
                'sourceType' => $fee->getSourceType()->value,
                'sourceId'   => $fee->getSourceId(),
                'amount'     => $amt,
                'createdAt'  => $fee->getCreatedAt(),
            ];
        }

        /** @var list<SubscriptionPayment> $payments */
        $payments = $this->em->getRepository(SubscriptionPayment::class)->findBy(
            ['invoice' => $invoice],
            ['paidAt' => 'ASC', 'id' => 'ASC']
        );

        $planName = null;
        foreach ($payments as $p) {
            if (null !== $p->getSubscription()?->getPlan()) {
                $planName = $p->getSubscription()->getPlan()->getName();
                break;
            }
        }

        $total = (float) $invoice->getTotal();
        $subscriptionPrice = InvoiceType::Subscription === $invoice->getType()
            ? $total
            : max(0.0, $total - $feesSum);

        return [
            'invoice' => [
                'id'                 => (int) $invoice->getId(),
                'invoiceNumber'      => (string) $invoice->getInvoiceNumber(),
                'agency_name'        => (string) $agency?->getName(),
                'agency_code'        => (string) $agency?->getCode(),
                'registrationNumber' => $agency?->getRegistrationNumber(),
                'taxNumber'          => $agency?->getTaxNumber(),
                'type'               => $invoice->getType()->value,
                'plan_name'          => $planName ?? 'Abonnement SaaS',
                'currency'           => (string) $invoice->getCurrency()?->getCode(),
                'status'             => $invoice->getStatus()->value,
                'issuedAt'           => $invoice->getIssuedAt() ?? $invoice->getCreatedAt(),
                'dueDate'            => $invoice->getDueDate(),
                'paidAt'             => $invoice->getPaidAt(),
                'periodStart'        => $invoice->getPeriodStart(),
                'periodEnd'          => $invoice->getPeriodEnd(),
                'subtotal'           => (float) $invoice->getSubtotal(),
                'discountTotal'      => (float) $invoice->getDiscountTotal(),
                'total'              => $total,
                'balanceDue'         => (float) $invoice->getBalanceDue(),
                'subscription_price' => $subscriptionPrice,
                'total_items_count'  => \count($feesBreakdown),
                'fees_price'         => $feesSum,
            ],
            'fees_breakdown' => $feesBreakdown,
            'payments'       => $payments,
        ];
    }
}
