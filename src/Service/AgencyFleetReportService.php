<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Agency;
use App\Entity\Bus;
use App\Entity\Currency;
use App\Entity\CurrencyAgency;
use App\Entity\ExchangeRate;
use App\Entity\Expense;
use App\Entity\Seat;
use App\Entity\Shipment;
use App\Entity\Ticket;
use App\Entity\Trip;
use App\Enum\ExpenseStatus;
use App\Enum\ExpenseType;
use App\Enum\ShipmentStatus;
use App\Enum\TicketStatus;
use App\Enum\TripStatus;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

final class AgencyFleetReportService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {}

    /**
     * Bilan financier par véhicule sur une période (Recettes Billets + Colis vs Frais Maintenance, en devise de base).
     *
     * @return array<string, mixed>
     */
    public function getFleetProfitabilityReport(
        Agency $agency,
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

        /** @var list<Bus> $buses */
        $buses = $this->em->getRepository(Bus::class)->findBy(
            ['agency' => $agency],
            ['plateNumber' => 'ASC']
        );

        $byBus = [];
        $plateToBusId = [];
        foreach ($buses as $bus) {
            $bId = (int) $bus->getId();
            $plate = (string) $bus->getPlateNumber();
            $plateToBusId[strtoupper($plate)] = $bId;

            $byBus[$bId] = [
                'brand'           => (string) $bus->getBrand(),
                'model'           => (string) $bus->getModel(),
                'plateNumber'     => $plate,
                'grossRevenue'    => 0.0,
                'maintenanceCost' => 0.0,
                'currency'        => $baseCode,
            ];
        }

        // 1. Recettes billetterie (billets valides / utilisés sur voyages de la période)
        /** @var list<Ticket> $tickets */
        $tickets = $this->em->createQueryBuilder()
            ->select('tk', 'res', 't', 'b', 'cur')
            ->from(Ticket::class, 'tk')
            ->join('tk.reservation', 'res')
            ->join('res.trip', 't')
            ->join('t.bus', 'b')
            ->join('tk.currency', 'cur')
            ->andWhere('tk.agency = :agency')
            ->andWhere('tk.status IN (:validStatuses)')
            ->andWhere('t.departureDate >= :from')
            ->andWhere('t.departureDate <= :to')
            ->setParameter('agency', $agency)
            ->setParameter('validStatuses', [TicketStatus::Paid->value, TicketStatus::Used->value])
            ->setParameter('from', $from, Types::DATE_IMMUTABLE)
            ->setParameter('to', $to, Types::DATE_IMMUTABLE)
            ->getQuery()
            ->getResult();

        foreach ($tickets as $tk) {
            $bId = (int) $tk->getReservation()?->getTrip()?->getBus()?->getId();
            if (!isset($byBus[$bId])) {
                continue;
            }
            $rate = $this->resolveRateToBase($agency, $tk->getCurrency(), $baseCurrency, $tk->getCreatedAt() ?? $from);
            $byBus[$bId]['grossRevenue'] += ((float) $tk->getPrice() * $rate);
        }

        // 2. Recettes fret & colis (colis non annulés transportés sur voyages de la période)
        /** @var list<Shipment> $shipments */
        $shipments = $this->em->createQueryBuilder()
            ->select('s', 't', 'b', 'cur')
            ->from(Shipment::class, 's')
            ->join('s.trip', 't')
            ->join('t.bus', 'b')
            ->join('s.currency', 'cur')
            ->andWhere('s.agency = :agency')
            ->andWhere('s.status != :cancelled')
            ->andWhere('t.departureDate >= :from')
            ->andWhere('t.departureDate <= :to')
            ->setParameter('agency', $agency)
            ->setParameter('cancelled', ShipmentStatus::Cancelled->value)
            ->setParameter('from', $from, Types::DATE_IMMUTABLE)
            ->setParameter('to', $to, Types::DATE_IMMUTABLE)
            ->getQuery()
            ->getResult();

        foreach ($shipments as $shp) {
            $bId = (int) $shp->getTrip()?->getBus()?->getId();
            if (!isset($byBus[$bId])) {
                continue;
            }
            $rate = $this->resolveRateToBase($agency, $shp->getCurrency(), $baseCurrency, $shp->getCreatedAt() ?? $from);
            $byBus[$bId]['grossRevenue'] += ((float) $shp->getPrice() * $rate);
        }

        // 3. Frais d'entretien enregistrés dans Expense (ExpenseType::Maintenance, statut Paid)
        /** @var list<Expense> $maintExpenses */
        $maintExpenses = $this->em->createQueryBuilder()
            ->select('e', 'cur')
            ->from(Expense::class, 'e')
            ->join('e.currency', 'cur')
            ->andWhere('e.agency = :agency')
            ->andWhere('e.type = :maintType')
            ->andWhere('e.status = :paid')
            ->andWhere('e.createdAt >= :from')
            ->andWhere('e.createdAt < :to')
            ->setParameter('agency', $agency)
            ->setParameter('maintType', ExpenseType::Maintenance->value)
            ->setParameter('paid', ExpenseStatus::Paid->value)
            ->setParameter('from', $from)
            ->setParameter('to', $toExclusive)
            ->getQuery()
            ->getResult();

        foreach ($maintExpenses as $exp) {
            $haystack = strtoupper(trim(($exp->getName() ?? '') . ' ' . ($exp->getDescription() ?? '')));
            foreach ($plateToBusId as $plate => $bId) {
                if ('' !== $plate && str_contains($haystack, $plate)) {
                    $rate = $this->resolveRateToBase($agency, $exp->getCurrency(), $baseCurrency, $exp->getCreatedAt() ?? $from);
                    $byBus[$bId]['maintenanceCost'] += ((float) $exp->getAmount() * $rate);
                    break;
                }
            }
        }

        $matrix = [];
        foreach ($byBus as $row) {
            $row['grossRevenue'] = round($row['grossRevenue'], 2);
            $row['maintenanceCost'] = round($row['maintenanceCost'], 2);
            $matrix[] = $row;
        }

        return [
            'date_from'       => $from->format('Y-m-d'),
            'date_to'         => $to->format('Y-m-d'),
            'vehicles_matrix' => $matrix,
        ];
    }

    /**
     * Fiche analytique d'un véhicule (taux d'occupation moyen, nombre de trajets, km parcourus).
     *
     * @return array<string, mixed>
     */
    public function getVehicleAnalytics(Agency $agency, string $plateNumber): array
    {
        $bus = $this->em->getRepository(Bus::class)->findOneBy([
            'agency'      => $agency,
            'plateNumber' => $plateNumber,
        ]);

        if (!$bus instanceof Bus) {
            return [
                'plate_number' => $plateNumber,
                'stats'        => [
                    'occupancyRate' => 0.0,
                    'totalTrips'    => 0,
                    'kmTraveled'    => 0,
                ],
            ];
        }

        /** @var list<Trip> $trips */
        $trips = $this->em->createQueryBuilder()
            ->select('t', 'r')
            ->from(Trip::class, 't')
            ->join('t.route', 'r')
            ->andWhere('t.bus = :bus')
            ->andWhere('t.status != :cancelled')
            ->setParameter('bus', $bus)
            ->setParameter('cancelled', TripStatus::Cancelled->value)
            ->getQuery()
            ->getResult();

        $totalTrips = \count($trips);
        $kmTraveled = 0.0;
        $tripIds = [];

        foreach ($trips as $trip) {
            $tripIds[] = (int) $trip->getId();
            $kmTraveled += (float) ($trip->getRoute()?->getDistance() ?? 0.0);
        }

        $activeSeatsCount = (int) $this->em->createQueryBuilder()
            ->select('COUNT(s.id)')
            ->from(Seat::class, 's')
            ->andWhere('s.bus = :bus')
            ->setParameter('bus', $bus)
            ->getQuery()
            ->getSingleScalarResult();


        $capacity = max(1, $activeSeatsCount);
        $totalSeatsOffered = $totalTrips * $capacity;
        $soldTickets = 0;

        if ([] !== $tripIds) {
            $soldTickets = (int) $this->em->createQueryBuilder()
                ->select('COUNT(tk.id)')
                ->from(Ticket::class, 'tk')
                ->join('tk.reservation', 'res')
                ->andWhere('IDENTITY(res.trip) IN (:tripIds)')
                ->andWhere('tk.status IN (:validStatuses)')
                ->setParameter('tripIds', $tripIds)
                ->setParameter('validStatuses', [TicketStatus::Paid->value, TicketStatus::Used->value])
                ->getQuery()
                ->getSingleScalarResult();
        }

        $occupancyRate = $totalSeatsOffered > 0
            ? round(min(100.0, ($soldTickets / $totalSeatsOffered) * 100), 1)
            : 0.0;

        return [
            'plate_number' => (string) $bus->getPlateNumber(),
            'stats'        => [
                'occupancyRate' => $occupancyRate,
                'totalTrips'    => $totalTrips,
                'kmTraveled'    => (int) round($kmTraveled),
            ],
        ];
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
