<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Agency;
use App\Entity\Currency;
use App\Entity\Subscription;
use App\Entity\Ticket;
use App\Entity\User;
use App\Enum\SubscriptionStatus;
use App\Enum\TicketStatus;
use App\Enum\UserType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;

final class PlatformDashboardService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Security $security,
    ) {}

    /**
     * @return array{
     *     permissions: array<string, bool>,
     *     stats: array{
     *         total_companies: int,
     *         active_companies: int,
     *         inactive_companies: int,
     *         alert_companies: int,
     *         unverified_companies: int,
     *         pending_subscriptions: int,
     *         tickets_today: int,
     *         partners: int,
     *         monthly_revenue_usd: float
     *     },
     *     recent_activities: list<array{
     *         company_name: string,
     *         company_code: string,
     *         event_type: string,
     *         details: string,
     *         created_at: \DateTimeImmutable,
     *         revenue: float
     *     }>,
     *     system_currencies: list<array{code: string, name: string}>
     * }
     */
    public function getOverview(): array
    {
        $now = new \DateTimeImmutable();
        $todayStart = $now->setTime(0, 0, 0);
        $inSevenDays = $now->modify('+7 days');
        $monthStart = $now->modify('first day of this month')->setTime(0, 0, 0);

        $perms = [
            'can_agency'   => $this->security->isGranted('agency.view'),
            'can_plan'     => $this->security->isGranted('plan.view'),
            'can_invoice'  => $this->security->isGranted('invoice.view'),
            'can_partner'  => $this->security->isGranted('partner.view'),
            'can_currency' => $this->security->isGranted('currency.view'),
            'can_report'   => $this->security->isGranted('report.view'),
        ];

        $totalCompanies = 0;
        $activeCompanies = 0;
        $inactiveCompanies = 0;
        $unverifiedCompanies = 0;
        $alertCompanies = 0;
        $pendingSubscriptions = 0;

        if ($perms['can_agency'] || $perms['can_plan']) {
            $totalCompanies = (int) $this->em->createQueryBuilder()
                ->select('COUNT(a.id)')
                ->from(Agency::class, 'a')
                ->getQuery()
                ->getSingleScalarResult();

            $activeCompanies = (int) $this->em->createQueryBuilder()
                ->select('COUNT(DISTINCT IDENTITY(s.agency))')
                ->from(Subscription::class, 's')
                ->andWhere('s.status = :active')
                ->andWhere('s.startAt <= :now')
                ->andWhere('s.endAt > :now')
                ->setParameter('active', SubscriptionStatus::Active)
                ->setParameter('now', $now)
                ->getQuery()
                ->getSingleScalarResult();

            $inactiveCompanies = max(0, $totalCompanies - $activeCompanies);

            $unverifiedCompanies = (int) $this->em->createQueryBuilder()
                ->select('COUNT(a.id)')
                ->from(Agency::class, 'a')
                ->andWhere('a.isVerified = :false OR a.registrationNumber IS NULL OR TRIM(a.registrationNumber) = :empty OR a.taxNumber IS NULL OR TRIM(a.taxNumber) = :empty')
                ->setParameter('false', false)
                ->setParameter('empty', '')
                ->getQuery()
                ->getSingleScalarResult();


            // Agences dont l'abonnement expire dans moins de 7 jours
            $activeRows = $this->em->createQueryBuilder()
                ->select('IDENTITY(s.agency) AS agencyId', 'MAX(s.endAt) AS maxEndAt')
                ->from(Subscription::class, 's')
                ->andWhere('s.status = :active')
                ->andWhere('s.endAt > :now')
                ->groupBy('s.agency')
                ->setParameter('active', SubscriptionStatus::Active)
                ->setParameter('now', $now)
                ->getQuery()
                ->getResult();

            $alertCompanies = 0;
            foreach ($activeRows as $row) {
                $maxEnd = $row['maxEndAt'] instanceof \DateTimeImmutable
                    ? $row['maxEndAt']
                    : new \DateTimeImmutable((string) $row['maxEndAt']);

                if ($maxEnd <= $inSevenDays) {
                    ++$alertCompanies;
                }
            }


            // Souscriptions en attente d'activation manuelle
            // Agences en attente d'activation (ayant une licence Suspended mais aucune licence Active en cours)
            $pendingSubscriptions = (int) $this->em->createQueryBuilder()
                ->select('COUNT(DISTINCT IDENTITY(s.agency))')
                ->from(Subscription::class, 's')
                ->andWhere('s.status = :suspended')
                ->andWhere('s.endAt > :now')
                ->andWhere('NOT EXISTS (
                    SELECT s2.id FROM App\Entity\Subscription s2
                    WHERE s2.agency = s.agency
                      AND s2.status = :active
                      AND s2.startAt <= :now
                      AND s2.endAt > :now
                )')
                ->setParameter('suspended', SubscriptionStatus::Suspended)
                ->setParameter('active', SubscriptionStatus::Active)
                ->setParameter('now', $now)
                ->getQuery()
                ->getSingleScalarResult();
        }

        $ticketsToday = 0;
        if ($perms['can_report'] || $perms['can_agency']) {
            $ticketsToday = (int) $this->em->createQueryBuilder()
                ->select('COUNT(t.id)')
                ->from(Ticket::class, 't')
                ->andWhere('t.createdAt >= :today')
                ->andWhere('t.status != :cancelled')
                ->setParameter('today', $todayStart)
                ->setParameter('cancelled', TicketStatus::Cancelled)
                ->getQuery()
                ->getSingleScalarResult();
        }

        $partnersCount = 0;
        if ($perms['can_partner']) {
            $partnersCount = (int) $this->em->createQueryBuilder()
                ->select('COUNT(u.id)')
                ->from(User::class, 'u')
                ->andWhere('u.userType = :partner')
                ->setParameter('partner', UserType::Partner)
                ->getQuery()
                ->getSingleScalarResult();
        }

        $monthlyRevenueUsd = 0.0;
        if ($perms['can_invoice'] || $perms['can_report']) {
            $nextMonthStart = $now->modify('first day of next month')->setTime(0, 0, 0);
            $monthlyRevenueUsd = (float) ($this->em->createQueryBuilder()
                ->select('COALESCE(SUM(sp.amount), 0)')
                ->from(\App\Entity\SubscriptionPayment::class, 'sp')
                ->andWhere('sp.status = :success')
                ->andWhere('sp.paidAt >= :monthStart')
                ->andWhere('sp.paidAt < :nextMonthStart')
                ->setParameter('success', \App\Enum\SubscriptionPaymentStatus::Success)
                ->setParameter('monthStart', $monthStart)
                ->setParameter('nextMonthStart', $nextMonthStart)
                ->getQuery()
                ->getSingleScalarResult() ?? 0);
        }

        $unpaidInvoicesCount = (int) $this->em->createQueryBuilder()
            ->select('COUNT(i.id)')
            ->from(\App\Entity\Invoice::class, 'i')
            ->andWhere('i.status IN (:unpaidStatuses)')
            ->andWhere('i.balanceDue > 0')
            ->setParameter('unpaidStatuses', [\App\Enum\InvoiceStatus::Issued, \App\Enum\InvoiceStatus::Overdue])
            ->getQuery()
            ->getSingleScalarResult();


        $unackedCommissionsRow = $this->em->createQueryBuilder()
            ->select('COUNT(cp.id) AS cnt, COALESCE(SUM(cp.amount), 0) AS totalAmt')
            ->from(\App\Entity\CommissionPayment::class, 'cp')
            ->andWhere('cp.status = :pendingAck')
            ->setParameter('pendingAck', \App\Enum\ProcessStatus::Pending)
            ->getQuery()
            ->getSingleResult();




        // Journal des souscriptions et licences récentes (5 dernières)
        $recentActivities = [];
        if ($perms['can_plan'] || $perms['can_agency']) {
            /** @var list<Subscription> $subs */
            $subs = $this->em->createQueryBuilder()
                ->select('s', 'a', 'p', 'c')
                ->from(Subscription::class, 's')
                ->join('s.agency', 'a')
                ->join('s.plan', 'p')
                ->join('p.currency', 'c')
                ->orderBy('s.createdAt', 'DESC')
                ->addOrderBy('s.id', 'DESC')
                ->setMaxResults(5)
                ->getQuery()
                ->getResult();

            $subIds = array_map(static fn(Subscription $s): int => (int) $s->getId(), $subs);
            $paidBySubId = [];

            if ([] !== $subIds) {
                /** @var list<array{subId: int, totalPaid: string}> $paidRows */
                $paidRows = $this->em->createQueryBuilder()
                    ->select('IDENTITY(sp.subscription) AS subId', 'COALESCE(SUM(sp.amount), 0) AS totalPaid')
                    ->from(\App\Entity\SubscriptionPayment::class, 'sp')
                    ->andWhere('sp.subscription IN (:subIds)')
                    ->andWhere('sp.status = :success')
                    ->groupBy('sp.subscription')
                    ->setParameter('subIds', $subIds)
                    ->setParameter('success', \App\Enum\SubscriptionPaymentStatus::Success)
                    ->getQuery()
                    ->getResult();

                foreach ($paidRows as $row) {
                    $paidBySubId[(int) $row['subId']] = (float) $row['totalPaid'];
                }
            }

            foreach ($subs as $sub) {
                $plan = $sub->getPlan();
                $agency = $sub->getAgency();
                $paidRevenue = $paidBySubId[(int) $sub->getId()] ?? 0.0;
                $isFreeTrial = SubscriptionStatus::Active === $sub->getStatus() && 0.0 === $paidRevenue && (float) ($plan?->getPrice() ?? 0) > 0;

                $eventType = match ($sub->getStatus()) {
                    SubscriptionStatus::Active    => $isFreeTrial ? 'Essai Promo' : 'Activation',
                    SubscriptionStatus::Expired   => 'Expiration',
                    SubscriptionStatus::Suspended => 'En attente',
                    SubscriptionStatus::Cancelled => 'Annulation',
                };

                $recentActivities[] = [
                    'company_name' => (string) $agency?->getName(),
                    'company_code' => (string) $agency?->getCode(),
                    'event_type'   => $eventType,
                    'details'      => sprintf(
                        'Forfait %s — échéance le %s',
                        (string) $plan?->getName(),
                        $sub->getEndAt()?->format('d/m/Y') ?? '-'
                    ),
                    'created_at'   => $sub->getCreatedAt() ?? $now,
                    'revenue'      => $paidRevenue,
                ];
            }
        }


        // Catalogue des devises système
        $systemCurrencies = [];
        if ($perms['can_currency']) {
            /** @var list<Currency> $currencies */
            $currencies = $this->em->getRepository(Currency::class)->findBy([], ['code' => 'ASC']);
            foreach ($currencies as $currency) {
                $systemCurrencies[] = [
                    'code' => (string) $currency->getCode(),
                    'name' => (string) $currency->getName(),
                ];
            }
        }

        return [
            'permissions'       => $perms,
            'stats'             => [
                'total_companies'       => $totalCompanies,
                'active_companies'      => $activeCompanies,
                'inactive_companies'    => $inactiveCompanies,
                'alert_companies'       => $alertCompanies,
                'unverified_companies'  => $unverifiedCompanies,
                'pending_subscriptions' => $pendingSubscriptions,
                'tickets_today'         => $ticketsToday,
                'partners'              => $partnersCount,
                'unpaid_invoices' => $unpaidInvoicesCount,
                'monthly_revenue_usd'   => $monthlyRevenueUsd,
                'unacked_commissions_count' => (int) ($unackedCommissionsRow['cnt'] ?? 0),
                'unacked_commissions_amount' => round((float) ($unackedCommissionsRow['totalAmt'] ?? 0), 2)
            ],
            'recent_activities' => $recentActivities,
            'system_currencies' => $systemCurrencies,
        ];
    }
}
