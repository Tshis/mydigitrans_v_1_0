<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Agency;
use App\Entity\Currency;
use App\Entity\Invoice;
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
                ->andWhere('a.isVerified = :false')
                ->setParameter('false', false)
                ->getQuery()
                ->getSingleScalarResult();

            // Agences dont l'abonnement expire dans moins de 7 jours
            $alertCompanies = (int) $this->em->createQueryBuilder()
                ->select('COUNT(DISTINCT IDENTITY(s.agency))')
                ->from(Subscription::class, 's')
                ->andWhere('s.status = :active')
                ->andWhere('s.endAt > :now')
                ->andWhere('s.endAt <= :limit')
                ->setParameter('active', SubscriptionStatus::Active)
                ->setParameter('now', $now)
                ->setParameter('limit', $inSevenDays)
                ->getQuery()
                ->getSingleScalarResult();

            // Souscriptions en attente d'activation manuelle
            $pendingSubscriptions = (int) $this->em->createQueryBuilder()
                ->select('COUNT(s.id)')
                ->from(Subscription::class, 's')
                ->andWhere('s.status = :suspended')
                ->andWhere('s.endAt > :now')
                ->setParameter('suspended', SubscriptionStatus::Suspended)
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
            $monthlyRevenueUsd = (float) ($this->em->createQueryBuilder()
                ->select('COALESCE(SUM(i.total), 0)')
                ->from(Invoice::class, 'i')
                ->andWhere('i.issuedAt >= :monthStart')
                ->setParameter('monthStart', $monthStart)
                ->getQuery()
                ->getSingleScalarResult() ?? 0);
        }

        // Journal des souscriptions et licences récentes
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
                ->setMaxResults(12)
                ->getQuery()
                ->getResult();

            foreach ($subs as $sub) {
                $plan = $sub->getPlan();
                $agency = $sub->getAgency();
                $isPromo = SubscriptionStatus::Active === $sub->getStatus()
                    && null !== $plan?->getPromoTrialDays()
                    && (float) $plan->getPrice() > 0;

                $eventType = match ($sub->getStatus()) {
                    SubscriptionStatus::Active    => $isPromo ? 'Essai Promo' : 'Activation',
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
                    'revenue'      => (SubscriptionStatus::Active === $sub->getStatus() && !$isPromo)
                        ? (float) ($plan?->getPrice() ?? 0)
                        : 0.0,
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
                'monthly_revenue_usd'   => $monthlyRevenueUsd,
            ],
            'recent_activities' => $recentActivities,
            'system_currencies' => $systemCurrencies,
        ];
    }
}
