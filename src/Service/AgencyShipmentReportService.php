<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Agency;
use App\Entity\AgencyPayment;
use App\Entity\Branch;
use App\Entity\Currency;
use App\Entity\CurrencyAgency;
use App\Entity\ExchangeRate;
use App\Entity\Shipment;
use App\Enum\PaymentStatus;
use App\Enum\PaymentType;
use App\Enum\ShipmentStatus;
use Doctrine\ORM\EntityManagerInterface;

final class AgencyShipmentReportService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {}

    /**
     * Synthèse du fret & colis par gare d'expédition sur la période (en devise de base).
     *
     * @return array<string, mixed>
     */
    public function getShipmentSummaryReport(
        Agency $agency,
        ?Branch $restrictedBranch,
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

        $qb = $this->em->createQueryBuilder()
            ->select('s', 'depBr', 'cur')
            ->from(Shipment::class, 's')
            ->join('s.departureAgencyBranch', 'depBr')
            ->join('s.currency', 'cur')
            ->andWhere('s.agency = :agency')
            ->andWhere('s.status != :cancelled')
            ->andWhere('s.createdAt >= :from')
            ->andWhere('s.createdAt < :to')
            ->setParameter('agency', $agency)
            ->setParameter('cancelled', ShipmentStatus::Cancelled->value)
            ->setParameter('from', $from)
            ->setParameter('to', $toExclusive);

        if (null !== $restrictedBranch) {
            $qb->andWhere('(s.departureAgencyBranch = :branch OR s.arrivalAgencyBranch = :branch)')
                ->setParameter('branch', $restrictedBranch);
        }

        /** @var list<Shipment> $shipments */
        $shipments = $qb->getQuery()->getResult();
        $paidRefs = $this->findPaidReferences($shipments);

        $byBranch = [];
        foreach ($shipments as $shp) {
            $br = $shp->getDepartureAgencyBranch();
            $bCode = (string) ($br?->getCode() ?? 'SIEGE');
            if (!isset($byBranch[$bCode])) {
                $byBranch[$bCode] = [
                    'branchCode'      => $bCode,
                    'branchName'      => (string) ($br?->getName() ?? 'Siège'),
                    'totalColis'      => 0,
                    'totalWeight'     => 0.0,
                    'prepaidRevenue'  => 0.0,
                    'postpaidRevenue' => 0.0,
                    'currency'        => $baseCode,
                ];
            }

            ++$byBranch[$bCode]['totalColis'];
            $byBranch[$bCode]['totalWeight'] += (float) ($shp->getWeight() ?? 0.0);

            $rate = $this->resolveRateToBase($agency, $shp->getCurrency(), $baseCurrency, $shp->getCreatedAt() ?? $from);
            $priceInBase = (float) $shp->getPrice() * $rate;

            if (isset($paidRefs[(string) $shp->getReference()])) {
                $byBranch[$bCode]['prepaidRevenue'] += $priceInBase;
            } else {
                $byBranch[$bCode]['postpaidRevenue'] += $priceInBase;
            }
        }

        $matrix = [];
        foreach ($byBranch as $row) {
            $row['totalWeight'] = round($row['totalWeight'], 2);
            $row['prepaidRevenue'] = round($row['prepaidRevenue'], 2);
            $row['postpaidRevenue'] = round($row['postpaidRevenue'], 2);
            $matrix[] = $row;
        }

        return [
            'date_from'       => $from->format('Y-m-d'),
            'date_to'         => $to->format('Y-m-d'),
            'shipment_matrix' => $matrix,
        ];
    }

    /**
     * Journal détaillé des expéditions d'une succursale donnée sur la période.
     *
     * @return array<string, mixed>
     */
    public function getBranchShipmentJournal(
        Agency $agency,
        string $branchCode,
        string $dateFrom,
        string $dateTo
    ): array {
        $from = (\DateTimeImmutable::createFromFormat('Y-m-d', $dateFrom) ?: new \DateTimeImmutable('first day of this month'))->setTime(0, 0);
        $to = (\DateTimeImmutable::createFromFormat('Y-m-d', $dateTo) ?: new \DateTimeImmutable())->setTime(0, 0);
        $toExclusive = $to->modify('+1 day');

        $branch = $this->em->getRepository(Branch::class)->findOneBy([
            'agency' => $agency,
            'code'   => $branchCode,
        ]);

        $qb = $this->em->createQueryBuilder()
            ->select('s', 'snd', 'rcv', 'cur')
            ->from(Shipment::class, 's')
            ->join('s.sender', 'snd')
            ->join('s.receiver', 'rcv')
            ->join('s.currency', 'cur')
            ->andWhere('s.agency = :agency')
            ->andWhere('s.status != :cancelled')
            ->andWhere('s.createdAt >= :from')
            ->andWhere('s.createdAt < :to')
            ->setParameter('agency', $agency)
            ->setParameter('cancelled', ShipmentStatus::Cancelled->value)
            ->setParameter('from', $from)
            ->setParameter('to', $toExclusive)
            ->orderBy('s.createdAt', 'DESC');

        if ($branch instanceof Branch) {
            $qb->andWhere('s.departureAgencyBranch = :branch')->setParameter('branch', $branch);
        }

        /** @var list<Shipment> $shipments */
        $shipments = $qb->getQuery()->getResult();
        $paidRefs = $this->findPaidReferences($shipments);

        $items = [];
        foreach ($shipments as $shp) {
            $isPaid = isset($paidRefs[(string) $shp->getReference()]);
            $items[] = [
                'code'          => (string) $shp->getReference(),
                'sender'        => (string) ($shp->getSender()?->getFullName() ?? '-'),
                'receiver'      => (string) ($shp->getReceiver()?->getFullName() ?? '-'),
                'label'         => sprintf('%s (%s)', (string) $shp->getDescription(), (string) $shp->getNature()),
                'weight'        => (float) ($shp->getWeight() ?? 0.0),
                'paymentMethod' => $isPaid ? 'prepaid' : 'postpaid',
                'price'         => (float) $shp->getPrice(),
                'currency'      => (string) ($shp->getCurrency()?->getCode() ?? ''),
                'createdAt'     => $shp->getCreatedAt(),
            ];
        }

        return [
            'branch_code' => $branchCode,
            'date_from'   => $from->format('Y-m-d'),
            'date_to'     => $to->format('Y-m-d'),
            'items'       => $items,
        ];
    }

    /**
     * @param list<Shipment> $shipments
     * @return array<string, true>
     */
    private function findPaidReferences(array $shipments): array
    {
        $refs = array_values(array_filter(array_map(static fn(Shipment $s): ?string => $s->getReference(), $shipments)));
        if ([] === $refs) {
            return [];
        }

        $rows = $this->em->createQueryBuilder()
            ->select('DISTINCT p.reference AS ref')
            ->from(AgencyPayment::class, 'p')
            ->andWhere('p.type = :type')
            ->andWhere('p.reference IN (:refs)')
            ->andWhere('p.status = :confirmed')
            ->setParameter('type', PaymentType::Shipment->value)
            ->setParameter('refs', $refs)
            ->setParameter('confirmed', PaymentStatus::Confirmed->value)
            ->getQuery()
            ->getArrayResult();

        $paid = [];
        foreach ($rows as $row) {
            $paid[(string) $row['ref']] = true;
        }

        return $paid;
    }

    private function resolveRateToBase(Agency $agency, ?Currency $fromCur, ?Currency $baseCurrency, \DateTimeImmutable $at): float
    {
        if (null === $fromCur || null === $baseCurrency || $fromCur->getId() === $baseCurrency->getId()) {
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
