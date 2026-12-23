<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Agency;
use App\Entity\Commission;
use App\Entity\CommissionPayment;
use App\Entity\Invoice;
use App\Entity\Subscription;
use App\Entity\SubscriptionPayment;
use App\Entity\User;
use App\Enum\CommissionSourceType;
use App\Enum\CommissionStatus;
use App\Enum\ProcessStatus;
use App\Enum\SubscriptionStatus;
use App\Enum\UserType;
use App\Service\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;

final class PartnerPortalService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AuditLogger $auditLogger
    ) {}

    public function ensureReferralToken(User $partner): string
    {
        $token = trim((string) $partner->getReferralToken());
        if ('' !== $token) {
            return $token;
        }

        $clean = strtoupper(substr((string) preg_replace('/[^A-Za-z]/', '', (string) $partner->getFirstname()), 0, 3));
        $clean = str_pad($clean, 3, 'X');
        $repo = $this->em->getRepository(User::class);

        for ($i = 0; $i < 30; ++$i) {
            $candidate = sprintf('MDT%s%03d', $clean, random_int(100, 999));
            if (null === $repo->findOneBy(['referralToken' => $candidate])) {
                $partner->setReferralToken($candidate);
                $this->em->flush();

                return $candidate;
            }
        }

        throw new \RuntimeException('Impossible de générer un code de parrainage unique.');
    }

    /**
     * Données réelles du tableau de bord de l'apporteur d'affaires.
     *
     * @return array<string, mixed>
     */
    public function buildDashboard(User $partner): array
    {
        $token = $this->ensureReferralToken($partner);



        /** @var list<Commission> $commissions */
        $commissions = $this->em->createQueryBuilder()
            ->select('c', 'cur')
            ->from(Commission::class, 'c')
            ->join('c.currency', 'cur')
            ->andWhere('c.user = :partner')
            ->setParameter('partner', $partner)
            ->orderBy('c.createdAt', 'DESC')
            ->addOrderBy('c.id', 'DESC')
            ->getQuery()
            ->getResult();

        $monthStart = (new \DateTimeImmutable('first day of this month'))->setTime(0, 0, 0);
        $pendingBalance = 0.0;
        $monthlyEarned = 0.0;

        foreach ($commissions as $com) {
            $status = $com->getStatus();
            if (CommissionStatus::Cancelled === $status) {
                continue;
            }
            $amt = (float) $com->getAmount();
            if (CommissionStatus::Approved === $status) {
                $pendingBalance += $amt;
            }
            if (null !== $com->getCreatedAt() && $com->getCreatedAt() >= $monthStart) {
                $monthlyEarned += $amt;
            }
        }

        // Filleuls directs (partenaires recrutés + agences parrainées)
        $directPartnersCount = (int) $this->em->createQueryBuilder()
            ->select('COUNT(u.id)')
            ->from(User::class, 'u')
            ->andWhere('u.parent = :partner')
            ->andWhere('u.userType = :pType')
            ->setParameter('partner', $partner)
            ->setParameter('pType', UserType::Partner)
            ->getQuery()
            ->getSingleScalarResult();

        $directAgenciesCount = (int) $this->em->createQueryBuilder()
            ->select('COUNT(a.id)')
            ->from(Agency::class, 'a')
            ->andWhere('a.parent = :partner')
            ->setParameter('partner', $partner)
            ->getQuery()
            ->getSingleScalarResult();

        $unackedRow = $this->em->createQueryBuilder()
            ->select('COUNT(cp.id) AS cnt, COALESCE(SUM(cp.amount), 0) AS totalAmt')
            ->from(CommissionPayment::class, 'cp')
            ->andWhere('cp.user = :partner')
            ->andWhere('cp.status = :pending')
            ->setParameter('partner', $partner)
            ->setParameter('pending', ProcessStatus::Pending)
            ->getQuery()
            ->getSingleResult();


        $recent = \array_slice($commissions, 0, 25);
        $sourceMeta = $this->resolveCommissionSources($recent);

        $recentRows = [];
        foreach ($recent as $com) {
            $cid = (int) $com->getId();
            $meta = $sourceMeta[$cid] ?? ['agency_name' => 'Souscription SaaS', 'invoice_number' => '-'];
            $recentRows[] = [
                'id'             => $cid,
                'agency_name'    => $meta['agency_name'],
                'invoice_number' => $meta['invoice_number'],
                'level'          => $com->getLevel(),
                'percentage'     => (float) $com->getPercentage(),
                'amount'         => (float) $com->getAmount(),
                'currency'       => (string) ($com->getCurrency()?->getCode() ?? 'USD'),
                'createdAt'      => $com->getCreatedAt(),
                'status'         => $com->getStatus()->value,
            ];
        }

        return [
            'partner_token' => $token,
            'stats'         => [
                'pending_balance' => round($pendingBalance, 2),
                'monthly_earned' => round($monthlyEarned, 2),
                'unacked_count' => (int) ($unackedRow['cnt'] ?? 0),
                'unacked_amount' => round((float) ($unackedRow['totalAmt'] ?? 0), 2),
                'filleuls_count'  => $directPartnersCount + $directAgenciesCount,
            ],
            'recent_commissions' => $recentRows,
        ];
    }

    /**
     * Cartographie du réseau direct (Niveau 1) et indirect (Niveau 2) du partenaire (Top 50 par défaut, 200 avec filtre).
     *
     * @param array{search?: string, type?: string, level?: string} $filters
     * @return list<array<string, mixed>>
     */
    public function buildNetwork(User $partner, array $filters = []): array
    {
        $now = new \DateTimeImmutable();
        $term = mb_strtolower(trim((string) ($filters['search'] ?? '')));
        $typeFilter = trim((string) ($filters['type'] ?? ''));
        $levelFilter = (int) ($filters['level'] ?? 0);
        $hasFilters = '' !== $term || '' !== $typeFilter || $levelFilter > 0;

        /** @var list<User> $level1Partners */
        $level1Partners = $this->em->getRepository(User::class)->findBy(
            ['parent' => $partner, 'userType' => UserType::Partner],
            ['createdAt' => 'DESC']
        );

        /** @var list<Agency> $level1Agencies */
        $level1Agencies = $this->em->getRepository(Agency::class)->findBy(
            ['parent' => $partner],
            ['createdAt' => 'DESC']
        );

        $level2Agencies = [];
        $level2Partners = [];
        foreach ($level1Partners as $childPartner) {
            foreach ($this->em->getRepository(Agency::class)->findBy(['parent' => $childPartner]) as $subAgency) {
                $level2Agencies[] = ['agency' => $subAgency, 'recruited_by' => $childPartner->getFullName()];
            }
            foreach ($this->em->getRepository(User::class)->findBy(['parent' => $childPartner, 'userType' => UserType::Partner]) as $subPartner) {
                $level2Partners[] = ['partner' => $subPartner, 'recruited_by' => $childPartner->getFullName()];
            }
        }

        $agencyGains = $this->computeGainsByAgency($partner);
        $rows = [];

        foreach ($level1Agencies as $agency) {
            $rows[] = [
                'id'                => (int) $agency->getId(),
                'name'              => (string) $agency->getName(),
                'type'              => 'agency',
                'level'             => 1,
                'recruited_by'      => null,
                'createdAt'         => $agency->getCreatedAt(),
                'isActive'          => $agency->isActive(),
                'license_status'    => $this->hasActiveSubscription($agency, $now) ? 'active' : 'expired',
                'total_contributed' => $agencyGains[(int) $agency->getId()] ?? 0.0,
            ];
        }

        foreach ($level1Partners as $p) {
            $rows[] = [
                'id'                => (int) $p->getId(),
                'name'              => $p->getFullName(),
                'type'              => 'partner',
                'level'             => 1,
                'recruited_by'      => null,
                'createdAt'         => $p->getCreatedAt(),
                'isActive'          => $p->isActive(),
                'license_status'    => $p->isActive() ? 'active' : 'expired',
                'total_contributed' => 0.0,
            ];
        }

        foreach ($level2Agencies as $item) {
            /** @var Agency $agency */
            $agency = $item['agency'];
            $rows[] = [
                'id'                => (int) $agency->getId(),
                'name'              => (string) $agency->getName(),
                'type'              => 'agency',
                'level'             => 2,
                'recruited_by'      => $item['recruited_by'],
                'createdAt'         => $agency->getCreatedAt(),
                'isActive'          => $agency->isActive(),
                'license_status'    => $this->hasActiveSubscription($agency, $now) ? 'active' : 'expired',
                'total_contributed' => $agencyGains[(int) $agency->getId()] ?? 0.0,
            ];
        }

        foreach ($level2Partners as $item) {
            /** @var User $p */
            $p = $item['partner'];
            $rows[] = [
                'id'                => (int) $p->getId(),
                'name'              => $p->getFullName(),
                'type'              => 'partner',
                'level'             => 2,
                'recruited_by'      => $item['recruited_by'],
                'createdAt'         => $p->getCreatedAt(),
                'isActive'          => $p->isActive(),
                'license_status'    => $p->isActive() ? 'active' : 'expired',
                'total_contributed' => 0.0,
            ];
        }

        if ($hasFilters) {
            $rows = array_values(array_filter($rows, static function (array $r) use ($term, $typeFilter, $levelFilter): bool {
                if ('' !== $term && !str_contains(mb_strtolower((string) $r['name']), $term) && !str_contains(mb_strtolower((string) ($r['recruited_by'] ?? '')), $term)) {
                    return false;
                }
                if ('' !== $typeFilter && $r['type'] !== $typeFilter) {
                    return false;
                }
                if ($levelFilter > 0 && (int) $r['level'] !== $levelFilter) {
                    return false;
                }

                return true;
            }));
        }

        usort($rows, static fn(array $a, array $b): int => ($b['createdAt']?->getTimestamp() ?? 0) <=> ($a['createdAt']?->getTimestamp() ?? 0));

        return \array_slice($rows, 0, $hasFilters ? 200 : 50);
    }

    /**
     * Historique des versements perçus par le partenaire (Top 25 par défaut, 150 avec filtre).
     *
     * @param array{status?: string, from?: string, to?: string} $filters
     * @return list<array<string, mixed>>
     */
    public function buildWithdrawals(User $partner, array $filters = []): array
    {
        $statusFilter = trim((string) ($filters['status'] ?? ''));
        $fromFilter = trim((string) ($filters['from'] ?? ''));
        $toFilter = trim((string) ($filters['to'] ?? ''));
        $hasFilters = '' !== $statusFilter || '' !== $fromFilter || '' !== $toFilter;

        $qb = $this->em->createQueryBuilder()
            ->select('cp', 'cur')
            ->from(CommissionPayment::class, 'cp')
            ->join('cp.currency', 'cur')
            ->andWhere('cp.user = :partner')
            ->setParameter('partner', $partner)
            ->orderBy('cp.createdAt', 'DESC')
            ->addOrderBy('cp.id', 'DESC')
            ->setMaxResults($hasFilters ? 150 : 25);

        if ('' !== $statusFilter && null !== ($enumStatus = ProcessStatus::tryFrom($statusFilter))) {
            $qb->andWhere('cp.status = :st')->setParameter('st', $enumStatus);
        }
        if ('' !== $fromFilter && false !== ($from = \DateTimeImmutable::createFromFormat('Y-m-d', $fromFilter))) {
            $qb->andWhere('cp.createdAt >= :from')->setParameter('from', $from->setTime(0, 0, 0));
        }
        if ('' !== $toFilter && false !== ($to = \DateTimeImmutable::createFromFormat('Y-m-d', $toFilter))) {
            $qb->andWhere('cp.createdAt <= :to')->setParameter('to', $to->setTime(23, 59, 59));
        }

        /** @var list<CommissionPayment> $payments */
        $payments = $qb->getQuery()->getResult();

        $rows = [];
        $filteredTotal = 0.0;
        foreach ($payments as $cp) {
            $statusVal = $cp->getStatus()->value;
            $amt = (float) $cp->getAmount();
            $filteredTotal += $amt;
            $rows[] = [
                'id'        => (int) $cp->getId(),
                'reference' => (string) $cp->getReference(),
                'method'    => $this->translateMethod((string) ($cp->getMethod() ?? 'cash')),
                'amount'    => $amt,
                'currency'  => (string) ($cp->getCurrency()?->getCode() ?? 'USD'),
                'paidAt'    => $cp->getPaidAt() ?? $cp->getCreatedAt(),
                'status'    => $statusVal,
                'can_ack'   => ProcessStatus::Pending === $cp->getStatus(),
            ];
        }

        $unackedRow = $this->em->createQueryBuilder()
            ->select('COUNT(cp.id) AS cnt, COALESCE(SUM(cp.amount), 0) AS totalAmt')
            ->from(CommissionPayment::class, 'cp')
            ->andWhere('cp.user = :partner')
            ->andWhere('cp.status = :pending')
            ->setParameter('partner', $partner)
            ->setParameter('pending', ProcessStatus::Pending)
            ->getQuery()
            ->getSingleResult();

        return [
            'rows'           => $rows,
            'filtered_total' => round($filteredTotal, 2),
            'filtered_count' => \count($rows),
            'unacked_count'  => (int) ($unackedRow['cnt'] ?? 0),
            'unacked_amount' => round((float) ($unackedRow['totalAmt'] ?? 0), 2),
        ];
    }


    public function acknowledgePayment(User $partner, int $paymentId): void
    {
        $payment = $this->em->getRepository(CommissionPayment::class)->find($paymentId);
        if (!$payment instanceof CommissionPayment || $payment->getUser()?->getId() !== $partner->getId()) {
            throw new \DomainException('Versement introuvable ou non autorisé.');
        }

        if (ProcessStatus::Pending !== $payment->getStatus()) {
            throw new \DomainException('Ce versement a déjà été émargé ou annulé.');
        }

        $payment->setStatus(ProcessStatus::Success);
        if (null === $payment->getPaidAt()) {
            $payment->setPaidAt(new \DateTimeImmutable());
        }

        $this->auditLogger->log(
            action: \App\Enum\AuditAction::ConfirmPayment,
            entityName: 'CommissionPayment',
            entityId: $payment->getId(),
            oldValues: ['status' => ProcessStatus::Pending->value],
            newValues: [
                'status'    => ProcessStatus::Success->value,
                'reference' => $payment->getReference(),
                'amount'    => $payment->getAmount(),
            ],
            actor: $partner,
            flush: false,
        );

        $this->em->flush();
    }


    /**
     * @param list<Commission> $commissions
     * @return array<int, array{agency_name: string, invoice_number: string}>
     */
    private function resolveCommissionSources(array $commissions): array
    {
        $out = [];
        foreach ($commissions as $com) {
            $cid = (int) $com->getId();
            $srcId = (int) $com->getSourceId();

            if (CommissionSourceType::Subscription === $com->getSourceType()) {
                $sub = $this->em->getRepository(Subscription::class)->find($srcId);
                $sp = $sub instanceof Subscription
                    ? $this->em->getRepository(SubscriptionPayment::class)->findOneBy(['subscription' => $sub], ['id' => 'DESC'])
                    : null;
                $out[$cid] = [
                    'agency_name'    => (string) ($sub?->getAgency()?->getName() ?? 'Compagnie SaaS'),
                    'invoice_number' => (string) ($sp?->getInvoice()?->getInvoiceNumber() ?? $sp?->getReference() ?? '-'),
                ];
            } else {
                $inv = $this->em->getRepository(Invoice::class)->find($srcId);
                $out[$cid] = [
                    'agency_name'    => (string) ($inv?->getAgency()?->getName() ?? 'Compagnie SaaS'),
                    'invoice_number' => (string) ($inv?->getInvoiceNumber() ?? '-'),
                ];
            }
        }

        return $out;
    }



    /**
     * @return array<int, float>
     */
    private function computeGainsByAgency(User $partner): array
    {
        /* @var list $commissions */
        $commissions = $this->em->createQueryBuilder()
            ->select('c')
            ->from(Commission::class, 'c')
            ->andWhere('c.user = :partner')
            ->andWhere('c.status <> :cancelled')
            ->setParameter('partner', $partner)
            ->setParameter('cancelled', CommissionStatus::Cancelled)
            ->getQuery()
            ->getResult();
        $byAgency = [];
        foreach ($commissions as $com) {
            $srcId = (int) $com->getSourceId();
            $agencyId = null;
            if (CommissionSourceType::Subscription === $com->getSourceType()) {
                $sub = $this->em->getRepository(Subscription::class)->find($srcId);
                $agencyId = $sub?->getAgency()?->getId();
            } else {
                $inv = $this->em->getRepository(Invoice::class)->find($srcId);
                $agencyId = $inv?->getAgency()?->getId();
            }
            if (null !== $agencyId) {
                $byAgency[$agencyId] = ($byAgency[$agencyId] ?? 0.0) + (float) $com->getAmount();
            }
        }
        return $byAgency;
    }
    private function hasActiveSubscription(Agency $agency, \DateTimeImmutable $now): bool
    {
        $cnt = (int) $this->em->createQueryBuilder()
            ->select('COUNT(s.id)')
            ->from(Subscription::class, 's')
            ->andWhere('s.agency = :agency')
            ->andWhere('s.status = :active')
            ->andWhere('s.endAt > :now')
            ->setParameter('agency', $agency)
            ->setParameter('active', SubscriptionStatus::Active)
            ->setParameter('now', $now)
            ->getQuery()
            ->getSingleScalarResult();
        return $cnt > 0;
    }
    private function translateMethod(string $method): string
    {
        return match ($method) {
            'mobile_money'  => 'Mobile Money',
            'bank_transfer' => 'Virement Bancaire',
            'cash'          => 'Espèces (Caisse Centrale)',
            default         => strtoupper($method),
        };
    }
}
