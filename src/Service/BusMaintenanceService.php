<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\admin\agency\BusMaintenanceDeclareData;
use App\Dto\admin\agency\BusMaintenanceResolveData;
use App\Entity\Agency;
use App\Entity\Bus;
use App\Entity\BusMaintenance;
use App\Entity\User;
use App\Enum\BusStatus;
use App\Enum\MaintenanceStatus;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Service de gestion de l'atelier central, des pannes et des interventions sur la flotte d'une agence.
 */
final class BusMaintenanceService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {}

    /**
     * Liste les interventions de l'atelier (mois en cours par défaut, Top 50 ; jusqu'à 200 avec filtre)
     * et calcule les KPIs de la période.
     *
     * @param array{bus_id?: int, status?: string, severity?: string, from?: string, to?: string} $filters
     * @return array{
     *     fleet: list<array<string, mixed>>,
     *     buses: list<Bus>,
     *     stats: array{total: int, broken: int, resolved: int, cancelled: int},
     *     filters: array{bus_id: int, status: string, severity: string, from: string, to: string, has_active: bool}
     * }
     */
    public function listAgencyMaintenances(Agency $agency, array $filters = []): array
    {
        $now = new \DateTimeImmutable();
        $defaultFrom = $now->modify('first day of this month')->format('Y-m-d');
        $defaultTo = $now->modify('last day of this month')->format('Y-m-d');

        $busId = (int) ($filters['bus_id'] ?? 0);
        $statusFilter = trim((string) ($filters['status'] ?? ''));
        $severityFilter = trim((string) ($filters['severity'] ?? ''));
        $rawFrom = trim((string) ($filters['from'] ?? ''));
        $rawTo = trim((string) ($filters['to'] ?? ''));

        $hasActive = $busId > 0 || '' !== $statusFilter || '' !== $severityFilter || '' !== $rawFrom || '' !== $rawTo;

        $fromDate = ('' !== $rawFrom && false !== ($pf = \DateTimeImmutable::createFromFormat('Y-m-d', $rawFrom)))
            ? $pf->setTime(0, 0, 0)
            : new \DateTimeImmutable($defaultFrom . ' 00:00:00');
        $toDate = ('' !== $rawTo && false !== ($pt = \DateTimeImmutable::createFromFormat('Y-m-d', $rawTo)))
            ? $pt->setTime(23, 59, 59)
            : new \DateTimeImmutable($defaultTo . ' 23:59:59');

        // 1. Statistiques périodiques (sur la période choisie ou le mois en cours)
        $statRows = $this->em->createQueryBuilder()
            ->select('m.status AS st, COUNT(m.id) AS cnt')
            ->from(BusMaintenance::class, 'm')
            ->join('m.bus', 'b')
            ->andWhere('b.agency = :agency')
            ->andWhere('m.reportedAt >= :from')
            ->andWhere('m.reportedAt <= :to')
            ->setParameter('agency', $agency)
            ->setParameter('from', $fromDate)
            ->setParameter('to', $toDate)
            ->groupBy('m.status')
            ->getQuery()
            ->getArrayResult();

        $stats = ['total' => 0, 'broken' => 0, 'resolved' => 0, 'cancelled' => 0];
        foreach ($statRows as $sr) {
            $stVal = $sr['st'] instanceof \BackedEnum ? $sr['st']->value : (string) $sr['st'];
            $cnt = (int) $sr['cnt'];
            $stats['total'] += $cnt;
            if (isset($stats[$stVal])) {
                $stats[$stVal] = $cnt;
            }
        }

        // Temps réel : véhicules actuellement immobilisés au garage (même entrés le mois précédent)
        $stats['broken'] = (int) $this->em->createQueryBuilder()
            ->select('COUNT(m.id)')
            ->from(BusMaintenance::class, 'm')
            ->join('m.bus', 'b')
            ->andWhere('b.agency = :agency')
            ->andWhere('m.status = :broken')
            ->setParameter('agency', $agency)
            ->setParameter('broken', MaintenanceStatus::Broken)
            ->getQuery()
            ->getSingleScalarResult();

        // 2. Liste des interventions
        $qb = $this->em->createQueryBuilder()
            ->select('m', 'b', 'rb', 'ub')
            ->from(BusMaintenance::class, 'm')
            ->join('m.bus', 'b')
            ->join('m.reportedBy', 'rb')
            ->leftJoin('m.updatedBy', 'ub')
            ->andWhere('b.agency = :agency')
            ->setParameter('agency', $agency)
            ->orderBy('m.reportedAt', 'DESC')
            ->setMaxResults($hasActive ? 200 : 50);

        if ($busId > 0) {
            $qb->andWhere('b.id = :busId')->setParameter('busId', $busId);
        }
        if ('' !== $statusFilter && null !== ($enumStatus = MaintenanceStatus::tryFrom($statusFilter))) {
            $qb->andWhere('m.status = :st')->setParameter('st', $enumStatus);
        }
        if ('' !== $severityFilter && null !== ($enumSev = \App\Enum\MaintenanceSeverity::tryFrom($severityFilter))) {
            $qb->andWhere('m.severity = :sev')->setParameter('sev', $enumSev);
        }

        if (!$hasActive) {
            // Par défaut : mois en cours + toutes les pannes encore ouvertes
            $qb->andWhere('((m.reportedAt >= :from AND m.reportedAt <= :to) OR m.status = :openBroken)')
                ->setParameter('from', $fromDate)
                ->setParameter('to', $toDate)
                ->setParameter('openBroken', MaintenanceStatus::Broken);
        } elseif ('' !== $rawFrom || '' !== $rawTo) {
            $qb->andWhere('m.reportedAt >= :from')
                ->andWhere('m.reportedAt <= :to')
                ->setParameter('from', $fromDate)
                ->setParameter('to', $toDate);
        }

        /** @var list<BusMaintenance> $logs */
        $logs = $qb->getQuery()->getResult();

        $fleetLogs = [];
        foreach ($logs as $log) {
            $status = $log->getStatus();
            $statusLabel = match ($status) {
                MaintenanceStatus::Broken    => 'En Panne',
                MaintenanceStatus::Resolved  => 'Résolu',
                MaintenanceStatus::Cancelled => 'Annulé',
            };

            $bus = $log->getBus();
            $fleetLogs[] = [
                'id'           => $log->getId(),
                'busCode'      => (string) $bus?->getCode(),
                'brand'        => (string) $bus?->getBrand(),
                'model'        => (string) $bus?->getModel(),
                'plateNumber'  => (string) $bus?->getPlateNumber(),
                'reportedAt'   => $log->getReportedAt(),
                'issuedAt'     => $log->getIssuedAt(),
                'resolvedAt'   => $log->getResolvedAt(),
                'severity'     => $log->getSeverity()->value,
                'mileage'      => $log->getMileage(),
                'solution'     => $log->getSolution(),
                'reportedBy'   => $log->getReportedBy()?->getFullName() ?? 'Inconnu',
                'updatedBy'    => $log->getUpdatedBy()?->getFullName(),
                'status'       => $status->value,
                'statusLabel'  => $statusLabel,
            ];
        }

        /** @var list<Bus> $buses */
        $buses = $this->em->getRepository(Bus::class)->findBy(
            ['agency' => $agency],
            ['plateNumber' => 'ASC']
        );

        return [
            'fleet'   => $fleetLogs,
            'buses'   => $buses,
            'stats'   => $stats,
            'filters' => [
                'bus_id'     => $busId,
                'status'     => $statusFilter,
                'severity'   => $severityFilter,
                'from'       => '' !== $rawFrom ? $rawFrom : $defaultFrom,
                'to'         => '' !== $rawTo ? $rawTo : $defaultTo,
                'has_active' => $hasActive,
            ],
        ];
    }


    /**
     * Retourne les véhicules actifs d'une agence disponibles pour une déclaration de panne.
     *
     * @return list<Bus>
     */
    public function operationalBuses(Agency $agency): array
    {
        return $this->em->getRepository(Bus::class)->findBy(
            ['agency' => $agency, 'status' => BusStatus::Active],
            ['plateNumber' => 'ASC']
        );
    }

    /**
     * Recherche un ticket de maintenance en vérifiant qu'il appartient bien à l'agence.
     */
    public function findAgencyMaintenance(Agency $agency, int $id): ?BusMaintenance
    {
        return $this->em->createQueryBuilder()
            ->select('m', 'b')
            ->from(BusMaintenance::class, 'm')
            ->join('m.bus', 'b')
            ->andWhere('b.agency = :agency')
            ->andWhere('m.id = :id')
            ->setParameter('agency', $agency)
            ->setParameter('id', $id)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Déclare une panne depuis l'atelier central à partir d'un DTO validé et immobilise le bus.
     *
     * @throws \DomainException
     */
    public function declareFault(User $actor, BusMaintenanceDeclareData $data): BusMaintenance
    {
        $agency = $actor->getAgency() ?? throw new \LogicException('Agence introuvable.');

        $bus = $this->em->getRepository(Bus::class)->findOneBy([
            'agency' => $agency,
            'code'   => (string) $data->busCode,
        ]);

        if (!$bus instanceof Bus) {
            throw new \DomainException('Véhicule introuvable dans votre agence.');
        }

        if (BusStatus::Inactive === $bus->getStatus()) {
            throw new \DomainException('Impossible de déclarer une panne sur un véhicule déclassé.');
        }

        $now = new \DateTimeImmutable();
        $recordedMileage = max($bus->getMileage(), (int) ($data->mileage ?? 0));

        $maintenance = new BusMaintenance();
        $maintenance->setBus($bus)
            ->setIssuedAt($data->issuedAt ?? $now)
            ->setReportedAt($now)
            ->setReportedBy($actor)
            ->setSeverity($data->severity)
            ->setMileage($recordedMileage)
            ->setSolution(trim((string) $data->issueDescription))
            ->setStatus(MaintenanceStatus::Broken);

        $bus->setMileage($recordedMileage)
            ->setStatus(BusStatus::Maintenance);

        $this->em->persist($maintenance);
        $this->em->flush();

        return $maintenance;
    }

    /**
     * Clôture une panne en cours à partir d'un DTO validé et remet le bus en service.
     *
     * @throws \DomainException
     */
    public function resolveFault(BusMaintenance $maintenance, User $actor, BusMaintenanceResolveData $data): void
    {
        if (MaintenanceStatus::Broken !== $maintenance->getStatus()) {
            throw new \DomainException('Ce ticket de maintenance n\'est plus ouvert.');
        }

        $resolution = trim((string) $data->solutionDescription);
        $previousNote = $maintenance->getSolution();
        $fullReport = $previousNote ? $previousNote . "\n--- Réparation ---\n" . $resolution : $resolution;

        $maintenance->setSolution($fullReport)
            ->setStatus(MaintenanceStatus::Resolved)
            ->setResolvedAt($data->resolvedAt ?? new \DateTimeImmutable())
            ->setUpdatedBy($actor);

        $bus = $maintenance->getBus();
        if ($bus instanceof Bus && BusStatus::Maintenance === $bus->getStatus()) {
            $bus->setStatus(BusStatus::Active);
        }

        $this->em->flush();
    }

    /**
     * Annule un ticket de panne ouvert par erreur et remet le véhicule en service.
     *
     * @throws \DomainException
     */
    public function cancelFault(BusMaintenance $maintenance, User $actor): void
    {
        if (MaintenanceStatus::Broken !== $maintenance->getStatus()) {
            throw new \DomainException('Seul un ticket ouvert peut être annulé.');
        }

        $maintenance->setStatus(MaintenanceStatus::Cancelled)
            ->setResolvedAt(new \DateTimeImmutable())
            ->setUpdatedBy($actor);

        $bus = $maintenance->getBus();
        if ($bus instanceof Bus && BusStatus::Maintenance === $bus->getStatus()) {
            $bus->setStatus(BusStatus::Active);
        }

        $this->em->flush();
    }
}
