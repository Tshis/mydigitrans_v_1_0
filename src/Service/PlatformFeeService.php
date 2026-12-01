<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Agency;
use App\Entity\Currency;
use App\Entity\PlatformFee;
use App\Entity\PlatformFeeRule;
use App\Entity\Shipment;
use App\Entity\Ticket;
use App\Enum\FeeSourceType;
use App\Enum\FeeType;
use App\Enum\PlatformFeeStatus;
use Doctrine\ORM\EntityManagerInterface;

final class PlatformFeeService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {}

    /**
     * Génère les frais plateforme lorsqu'un billet est scanné à l'embarquement (TicketStatus::Used).
     */
    public function recordForUsedTicket(Ticket $ticket): int
    {
        $agency = $ticket->getAgency();
        $currency = $ticket->getCurrency();
        if (!$agency instanceof Agency || !$currency instanceof Currency || null === $ticket->getId()) {
            return 0;
        }

        return $this->applyRules(
            agency: $agency,
            sourceType: FeeSourceType::Reservation,
            sourceId: (int) $ticket->getId(),
            baseAmount: (float) $ticket->getPrice(),
            sourceCurrency: $currency
        );
    }

    /**
     * Génère les frais plateforme lorsqu'un colis est livré au destinataire (ShipmentStatus::Delivered).
     */
    public function recordForDeliveredShipment(Shipment $shipment): int
    {
        $agency = $shipment->getAgency();
        $currency = $shipment->getCurrency();
        if (!$agency instanceof Agency || !$currency instanceof Currency || null === $shipment->getId()) {
            return 0;
        }

        return $this->applyRules(
            agency: $agency,
            sourceType: FeeSourceType::Shipment,
            sourceId: (int) $shipment->getId(),
            baseAmount: (float) $shipment->getPrice(),
            sourceCurrency: $currency
        );
    }


    private function applyRules(
        Agency $agency,
        FeeSourceType $sourceType,
        int $sourceId,
        float $baseAmount,
        Currency $sourceCurrency
    ): int {
        // 1. Règles spécifiques à l'agence en priorité
        /** @var list<PlatformFeeRule> $agencyRules */
        $agencyRules = $this->em->createQueryBuilder()
            ->select('r')
            ->from(PlatformFeeRule::class, 'r')
            ->andWhere('r.agency = :agency')
            ->andWhere('r.sourceType = :sourceType')
            ->andWhere('r.isActive = :active')
            ->setParameter('agency', $agency)
            ->setParameter('sourceType', $sourceType->value)
            ->setParameter('active', true)
            ->getQuery()
            ->getResult();

        // 2. Sinon règles globales de la plateforme (agency IS NULL)
        $rules = [] !== $agencyRules
            ? $agencyRules
            : $this->em->createQueryBuilder()
            ->select('r')
            ->from(PlatformFeeRule::class, 'r')
            ->andWhere('r.agency IS NULL')
            ->andWhere('r.sourceType = :sourceType')
            ->andWhere('r.isActive = :active')
            ->setParameter('sourceType', $sourceType->value)
            ->setParameter('active', true)
            ->getQuery()
            ->getResult();

        if ([] === $rules) {
            return 0;
        }

        $createdCount = 0;

        foreach ($rules as $rule) {
            $existing = $this->em->createQueryBuilder()
                ->select('pf.id')
                ->from(PlatformFee::class, 'pf')
                ->andWhere('pf.rule = :rule')
                ->andWhere('pf.sourceType = :sourceType')
                ->andWhere('pf.sourceId = :sourceId')
                ->setParameter('rule', $rule)
                ->setParameter('sourceType', $sourceType->value)
                ->setParameter('sourceId', $sourceId)
                ->setMaxResults(1)
                ->getQuery()
                ->getOneOrNullResult();

            if (null !== $existing) {
                continue;
            }

            $ruleVal = (float) ($rule->getValue() ?? 0.0);
            if ($ruleVal <= 0.0) {
                continue;
            }

            if (FeeType::Percent === $rule->getFeeType()) {
                $feeAmount = round(($baseAmount * $ruleVal) / 100.0, 2);
                $feeCurrency = $sourceCurrency;
            } else {
                $feeCurrency = $rule->getCurrency() ?? $sourceCurrency;
                $feeAmount = round($ruleVal, 2);
            }

            if ($feeAmount <= 0.0) {
                continue;
            }

            $fee = (new PlatformFee())
                ->setAgency($agency)
                ->setRule($rule)
                ->setSourceType($sourceType)
                ->setSourceId($sourceId)
                ->setAmount(number_format($feeAmount, 2, '.', ''))
                ->setCurrency($feeCurrency)
                ->setStatus(PlatformFeeStatus::Pending);

            $this->em->persist($fee);
            ++$createdCount;
        }

        return $createdCount;
    }
}
