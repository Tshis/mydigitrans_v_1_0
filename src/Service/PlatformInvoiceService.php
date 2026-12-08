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
     */
    public function getOverview(): array
    {
        /** @var list<Invoice> $invoices */
        $invoices = $this->em->createQueryBuilder()
            ->select('i', 'a', 'c')
            ->from(Invoice::class, 'i')
            ->join('i.agency', 'a')
            ->join('i.currency', 'c')
            ->orderBy('i.issuedAt', 'DESC')
            ->addOrderBy('i.id', 'DESC')
            ->getQuery()
            ->getResult();

        $paidTotal = 0.0;
        $issuedTotal = 0.0;
        $overdueTotal = 0.0;
        $globalList = [];

        foreach ($invoices as $inv) {
            $status = $inv->getStatus();
            $total = (float) $inv->getTotal();
            $balanceDue = (float) $inv->getBalanceDue();

            if (InvoiceStatus::Paid === $status) {
                $paidTotal += $total;
            } elseif (InvoiceStatus::Overdue === $status) {
                $overdueTotal += $balanceDue;
            } elseif (InvoiceStatus::Cancelled !== $status) {
                // Issued, Draft, PartiallyPaid : somme réellement encaissée + reste à percevoir
                $paidTotal += max(0.0, $total - $balanceDue);
                $issuedTotal += $balanceDue;
            }

            $globalList[] = [
                'id'            => (int) $inv->getId(),
                'invoiceNumber' => (string) $inv->getInvoiceNumber(),
                'agency_name'   => (string) $inv->getAgency()?->getName(),
                'agency_code'   => (string) $inv->getAgency()?->getCode(),
                'type'          => $inv->getType()->value,
                'currency'      => (string) $inv->getCurrency()?->getCode(),
                'status'        => $status->value,
                'issuedAt'      => $inv->getIssuedAt() ?? $inv->getCreatedAt(),
                'periodStart'   => $inv->getPeriodStart(),
                'periodEnd'     => $inv->getPeriodEnd(),
                'total'         => $total,
                'balanceDue'    => $balanceDue,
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
