<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\public\agency\AgencyRegistrationData;
use App\Entity\Agency;
use App\Entity\Branch;
use App\Entity\Currency;
use App\Entity\CurrencyAgency;
use App\Entity\Invoice;
use App\Entity\Subscription;
use App\Entity\SubscriptionPlan;
use App\Entity\User;
use App\Enum\ActiveStatus;
use App\Enum\SubscriptionStatus;
use Symfony\Component\Intl\Countries;
use Doctrine\ORM\EntityManagerInterface;

final class PlatformAgencyService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AgencyRegistrationService $registrationService,
    ) {}


    /**
     * @return array{
     *     stats: array{total: int, active: int, inactive: int, alert: int},
     *     companies_list: list<array<string, mixed>>
     * }
     */
    public function getPortfolioOverview(): array
    {
        $now = new \DateTimeImmutable();
        $inSevenDays = $now->modify('+7 days');

        /** @var list<Agency> $agencies */
        $agencies = $this->em->getRepository(Agency::class)->findBy([], ['createdAt' => 'DESC', 'id' => 'DESC']);

        $list = [];
        $activeCount = 0;
        $inactiveCount = 0;
        $alertCount = 0;

        // Comptage groupé des factures impayées (Issued / Overdue) par agence
        $unpaidRows = $this->em->createQueryBuilder()
            ->select('IDENTITY(i.agency) AS agencyId, COUNT(i.id) AS cnt, COALESCE(SUM(i.balanceDue), 0) AS totalDue')
            ->from(Invoice::class, 'i')
            ->andWhere('i.status IN (:unpaidStatuses)')
            ->andWhere('i.balanceDue > 0')
            ->setParameter('unpaidStatuses', [\App\Enum\InvoiceStatus::Issued, \App\Enum\InvoiceStatus::Overdue])
            ->groupBy('i.agency')
            ->getQuery()
            ->getArrayResult();

        $unpaidMap = [];
        foreach ($unpaidRows as $row) {
            $unpaidMap[(int) $row['agencyId']] = [
                'count'  => (int) $row['cnt'],
                'amount' => (float) $row['totalDue'],
            ];
        }


        foreach ($agencies as $agency) {
            $baseCurrency = $this->findBaseCurrencyCode($agency);
            $summary = $this->resolveEffectiveSubscriptionSummary($agency, $now);

            $planName = $summary['plan_name'];
            $expiredAt = $summary['end_at'];
            $effectiveStatus = $summary['status'];

            $statusLabel = 'Expiré';
            if (!$agency->isActive()) {
                $statusLabel = 'Suspendu';
                ++$inactiveCount;
            } elseif (
                SubscriptionStatus::Active === $effectiveStatus
                && null !== $expiredAt
                && $expiredAt > $now
            ) {
                $statusLabel = 'Actif';
                ++$activeCount;
                if ($expiredAt <= $inSevenDays) {
                    ++$alertCount;
                }
            } elseif (SubscriptionStatus::Suspended === $effectiveStatus) {
                $statusLabel = 'En attente';
                ++$inactiveCount;
            } else {
                ++$inactiveCount;
            }

            $rawCountry = strtoupper(trim((string) $agency->getCountry()));
            $countryLabel = (2 === \strlen($rawCountry) && Countries::exists($rawCountry))
                ? Countries::getName($rawCountry, 'fr')
                : (string) $agency->getCountry();

            $hasRccm = null !== $agency->getRegistrationNumber() && '' !== trim((string) $agency->getRegistrationNumber());
            $hasNif = null !== $agency->getTaxNumber() && '' !== trim((string) $agency->getTaxNumber());

            $list[] = [
                'id'            => (int) $agency->getId(),
                'code'          => (string) $agency->getCode(),
                'name'          => (string) $agency->getName(),
                'country'       => $countryLabel,
                'base_currency' => $baseCurrency,
                'plan_name'     => $planName,
                'expired_at'    => $expiredAt,
                'status'        => $statusLabel,
                'is_verified'   => $agency->isVerified(),
                'has_rccm'      => $hasRccm,
                'has_nif'       => $hasNif,
                'missing_docs'  => !$hasRccm || !$hasNif,
                'phone' => (string) ($agency->getPhone() ?? ''),
                'unpaid_invoices_count'  => $unpaidMap[(int) $agency->getId()]['count'] ?? 0,
                'unpaid_invoices_amount' => $unpaidMap[(int) $agency->getId()]['amount'] ?? 0.0,

            ];
        }

        return [
            'stats' => [
                'total'    => \count($agencies),
                'active'   => $activeCount,
                'inactive' => $inactiveCount,
                'alert'    => $alertCount,
            ],
            'companies_list' => $list,
        ];
    }





    /**
     * Création complète d'une agence par la Plateforme (Compagnie + Siège + Admin + Devise Base + Abonnement).
     *
     * @param array<string, mixed> $payload
     */
    public function createAgencyByPlatform(User $platformActor, array $payload): Agency
    {
        $now = new \DateTimeImmutable();
        $city = $payload['city'] instanceof \App\Entity\City
            ? $payload['city']
            : $this->em->getRepository(\App\Entity\City::class)->find((int) ($payload['city'] ?? 0));
        if (!$city instanceof \App\Entity\City) {
            throw new \DomainException('Veuillez sélectionner une ville valide pour le siège de l\'agence.');
        }

        $dto = new AgencyRegistrationData();
        $dto->agencyName = (string) ($payload['name'] ?? '');
        $dto->agencyEmail = (string) ($payload['email'] ?? '');
        $dto->agencyPhone = (string) ($payload['phone'] ?? '');
        $dto->address = (string) ($payload['address'] ?? '');
        $dto->city = $city;
        $dto->registrationNumber = (string) ($payload['registration_number'] ?? '');
        $dto->taxNumber = (string) ($payload['tax_number'] ?? '');
        $dto->ownerFirstname = (string) ($payload['owner_firstname'] ?? 'Administrateur');
        $dto->ownerLastname = (string) ($payload['owner_lastname'] ?? $dto->agencyName);
        $dto->ownerEmail = (string) ($payload['owner_email'] ?? $dto->agencyEmail);
        $dto->ownerPhone = (string) ($payload['owner_phone'] ?? $dto->agencyPhone);
        $dto->password = (string) ($payload['owner_password'] ?? 'Mdt@2026!');

        $result = $this->registrationService->register($dto, $now);
        $agency = $result->agency;

        if (!empty($payload['is_verified'])) {
            $agency->setIsVerified(true);
        }

        // Initialisation de la devise de base (CurrencyAgency)
        $baseCurrencyCode = strtoupper(trim((string) ($payload['base_currency'] ?? 'CDF')));
        $currency = $this->em->getRepository(Currency::class)->findOneBy(['code' => $baseCurrencyCode]);
        if ($currency instanceof Currency) {
            $ca = (new CurrencyAgency())
                ->setAgency($agency)
                ->setCurrency($currency)
                ->setIsBase(true);
            $this->em->persist($ca);
        }

        // Attribution du forfait choisi
        $planId = (int) ($payload['plan_id'] ?? 0);
        $plan = $this->em->getRepository(SubscriptionPlan::class)->find($planId);
        if ($plan instanceof SubscriptionPlan) {
            $endAtInput = trim((string) ($payload['expired_at'] ?? ''));
            $endAt = '' !== $endAtInput
                ? new \DateTimeImmutable($endAtInput . ' 23:59:59')
                : $now->modify(sprintf('+%d days', (int) $plan->getDurationDays()));

            $subStatus = 'suspended' === ($payload['subscription_status'] ?? 'active')
                ? SubscriptionStatus::Suspended
                : SubscriptionStatus::Active;

            $managedActor = null !== $platformActor->getId()
                ? ($this->em->find(User::class, (int) $platformActor->getId()) ?? $platformActor)
                : $platformActor;

            $sub = (new Subscription())
                ->setAgency($agency)
                ->setPlan($plan)
                ->setStartAt($now)
                ->setEndAt($endAt)
                ->setStatus($subStatus)
                ->setCreatedBy($managedActor);
            $this->em->persist($sub);
        }

        $this->em->flush();

        return $agency;
    }

    /**
     * @return array<string, mixed>
     */
    public function getAgencyProfile(Agency $agency): array
    {
        $latestSub = $this->findLatestSubscription($agency);
        $branches = $this->em->getRepository(Branch::class)->findBy(['agency' => $agency], ['createdAt' => 'ASC']);

        $branchRows = [];
        foreach ($branches as $b) {
            $branchRows[] = [
                'id'         => (int) $b->getId(),
                'code'       => (string) $b->getCode(),
                'name'       => (string) $b->getName(),
                'city' => (string) ($b->getCity()?->getName() ?? ''),
                'created_at' => $b->getCreatedAt(),
                'status'     => $b->getStatus()->value,
            ];
        }

        return [
            'agency' => [
                'id'                 => (int) $agency->getId(),
                'code'               => (string) $agency->getCode(),
                'name'               => (string) $agency->getName(),
                'email'              => (string) $agency->getEmail(),
                'phone'              => (string) $agency->getPhone(),
                'address'            => (string) $agency->getAddress(),
                'country'            => (string) $agency->getCountry(),
                'city'               => (string) $agency->getCity(),
                'registrationNumber' => $agency->getRegistrationNumber(),
                'taxNumber'          => $agency->getTaxNumber(),
                'plan_id'            => $latestSub?->getPlan()?->getId(),
                'plan_name'          => $latestSub?->getPlan()?->getName() ?? 'Aucun forfait',
                'sub_status'         => $latestSub?->getStatus()->value ?? 'expired',
                'expired_at'         => $latestSub?->getEndAt() ?? new \DateTimeImmutable('-1 day'),
                'base_currency'      => $this->findBaseCurrencyCode($agency),
                'isVerified'         => $agency->isVerified(),
                'isActive'           => $agency->isActive(),
            ],
            'branches' => $branchRows,
            'plans'    => $this->em->getRepository(SubscriptionPlan::class)->findBy(['status' => ActiveStatus::Active], ['price' => 'ASC']),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function updateAgency(User $platformActor, Agency $agency, array $payload): void
    {
        $agency
            ->setName(trim((string) ($payload['name'] ?? $agency->getName())))
            ->setEmail(mb_strtolower(trim((string) ($payload['email'] ?? $agency->getEmail()))))
            ->setPhone(trim((string) ($payload['phone'] ?? $agency->getPhone())))
            ->setAddress(trim((string) ($payload['address'] ?? $agency->getAddress())))
            ->setRegistrationNumber(null !== ($payload['registration_number'] ?? null) && '' !== trim((string) $payload['registration_number']) ? trim((string) $payload['registration_number']) : null)
            ->setTaxNumber(null !== ($payload['tax_number'] ?? null) && '' !== trim((string) $payload['tax_number']) ? trim((string) $payload['tax_number']) : null)
            ->setIsVerified(!empty($payload['is_verified']))
            ->setIsActive(!empty($payload['is_active']));

        $planId = (int) ($payload['plan_id'] ?? 0);
        $endAtInput = trim((string) ($payload['expired_at'] ?? ''));

        if ($planId > 0 && '' !== $endAtInput) {
            $plan = $this->em->getRepository(SubscriptionPlan::class)->find($planId);
            if ($plan instanceof SubscriptionPlan) {
                $now = new \DateTimeImmutable();

                $endAt = new \DateTimeImmutable($endAtInput . ' 23:59:59');
                $latestSub = $this->findLatestSubscription($agency);
                if ($latestSub instanceof Subscription && $latestSub->getPlan()?->getId() === $plan->getId()) {
                    $latestSub->setEndAt($endAt);
                    if ($endAt > $now) {
                        $latestSub->setStatus(SubscriptionStatus::Active);
                    }
                } else {
                    $newSub = (new Subscription())
                        ->setAgency($agency)
                        ->setPlan($plan)
                        ->setStartAt($now)
                        ->setEndAt($endAt)
                        ->setStatus($endAt > $now ? SubscriptionStatus::Active : SubscriptionStatus::Expired)
                        ->setCreatedBy($platformActor);
                    $this->em->persist($newSub);
                }
            }
        }
        $this->em->flush();
    }
    /**
     * @return list<array<string, mixed>>
     */
    public function getAgencyInvoices(Agency $agency): array
    {
        /* @var list $invoices */
        $invoices = $this->em->getRepository(Invoice::class)->findBy(['agency' => $agency], ['issuedAt' => 'DESC', 'id' => 'DESC']);
        $rows = [];
        foreach ($invoices as $inv) {
            $rows[] = [
                'id'            => (int) $inv->getId(),
                'invoiceNumber' => (string) $inv->getInvoiceNumber(),
                'type'          => $inv->getType()->value,
                'currency'      => (string) $inv->getCurrency()?->getCode(),
                'status'        => $inv->getStatus()->value,
                'issuedAt'      => $inv->getIssuedAt(),
                'periodStart'   => $inv->getPeriodStart(),
                'periodEnd'     => $inv->getPeriodEnd(),
                'total'         => (float) $inv->getTotal(),
                'balanceDue'    => (float) $inv->getBalanceDue(),
            ];
        }
        return $rows;
    }
    private function findBaseCurrencyCode(Agency $agency): string
    {
        $ca = $this->em->getRepository(CurrencyAgency::class)->findOneBy([
            'agency' => $agency,
            'isBase' => true,
        ]);
        return (string) ($ca?->getCurrency()?->getCode() ?? 'CDF');
    }
    private function findLatestSubscription(Agency $agency): ?Subscription
    {
        return $this->em->getRepository(Subscription::class)->findOneBy(
            ['agency' => $agency],
            ['endAt' => 'DESC', 'id' => 'DESC']
        );
    }

    /**
     * @return array{plan_name: string, end_at: ?\DateTimeImmutable, status: ?SubscriptionStatus}
     */
    private function resolveEffectiveSubscriptionSummary(Agency $agency, \DateTimeImmutable $now): array
    {
        /** @var list<Subscription> $subs */
        $subs = $this->em->createQueryBuilder()
            ->select('s', 'p')
            ->from(Subscription::class, 's')
            ->join('s.plan', 'p')
            ->andWhere('s.agency = :agency')
            ->setParameter('agency', $agency)
            ->orderBy('s.startAt', 'ASC')
            ->addOrderBy('s.endAt', 'ASC')
            ->getQuery()
            ->getResult();

        if ([] === $subs) {
            return ['plan_name' => 'Aucun forfait', 'end_at' => null, 'status' => null];
        }

        $activeSubs = array_values(array_filter(
            $subs,
            static fn(Subscription $s): bool => SubscriptionStatus::Active === $s->getStatus() && null !== $s->getEndAt() && $s->getEndAt() > $now
        ));

        if ([] !== $activeSubs) {
            $firstActive = $activeSubs[0];
            $cumulativeEnd = $firstActive->getEndAt();

            foreach ($activeSubs as $aSub) {
                $sStart = $aSub->getStartAt();
                $sEnd = $aSub->getEndAt();
                if (null !== $sStart && null !== $sEnd && null !== $cumulativeEnd && $sStart <= $cumulativeEnd->modify('+1 day') && $sEnd > $cumulativeEnd) {
                    $cumulativeEnd = $sEnd;
                }
            }

            return [
                'plan_name' => (string) ($firstActive->getPlan()?->getName() ?? 'Standard'),
                'end_at'    => $cumulativeEnd,
                'status'    => SubscriptionStatus::Active,
            ];
        }

        /** @var Subscription $last */
        $last = end($subs);

        return [
            'plan_name' => (string) ($last->getPlan()?->getName() ?? 'Aucun forfait'),
            'end_at'    => $last->getEndAt(),
            'status'    => $last->getStatus(),
        ];
    }


    //--
    public function createAgencyFromDto(User $platformActor, \App\Dto\admin\platform\PlatformAgencyCreateData $dto): Agency
    {
        return $this->createAgencyByPlatform($platformActor, [
            'name'                => $dto->name,
            'email'               => $dto->email,
            'phone'               => $dto->phone,
            'address'             => $dto->address,
            'registration_number' => $dto->registrationNumber,
            'tax_number'          => $dto->taxNumber,
            'owner_firstname'     => $dto->ownerFirstname,
            'owner_lastname'      => $dto->ownerLastname,
            'owner_email'         => $dto->ownerEmail,
            'owner_phone'         => $dto->phone,
            'owner_password'      => $dto->ownerPassword,
            'city'                => $dto->city,
            'base_currency'       => $dto->baseCurrency?->getCode(),
            'plan_id'             => $dto->plan?->getId(),
            'subscription_status' => $dto->subscriptionStatus->value,
            'expired_at'          => $dto->expiredAt?->format('Y-m-d'),
            'is_verified'         => $dto->isVerified,
        ]);
    }

    public function updateAgencyFromDto(User $platformActor, Agency $agency, \App\Dto\admin\platform\PlatformAgencyEditData $dto): void
    {
        $this->updateAgency($platformActor, $agency, [
            'name'                => $dto->name,
            'email'               => $dto->email,
            'phone'               => $dto->phone,
            'address'             => $dto->address,
            'registration_number' => $dto->registrationNumber,
            'tax_number'          => $dto->taxNumber,
            'plan_id'             => $dto->plan?->getId(),
            'expired_at'          => $dto->expiredAt?->format('Y-m-d'),
            'is_verified'         => $dto->isVerified,
            'is_active'           => $dto->isActive,
        ]);
    }
}
