<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\admin\platform\PartnerFormData;
use App\Entity\Commission;
use App\Entity\User;
use App\Enum\CommissionStatus;
use App\Enum\UserType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class PlatformPartnerService
{
    private const DEFAULT_LIMIT = 50;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserPasswordHasherInterface $passwordHasher,
    ) {}

    /**
     * @param array{search?: string, parent?: ?User, status?: string} $filters
     * @return list<array<string, mixed>>
     */
    public function listPartners(array $filters = []): array
    {
        $term = mb_strtolower(trim((string) ($filters['search'] ?? '')));
        $parentFilter = $filters['parent'] ?? null;
        $statusFilter = trim((string) ($filters['status'] ?? ''));
        $hasFilters = '' !== $term || ($parentFilter instanceof User) || '' !== $statusFilter;

        $qb = $this->em->createQueryBuilder()
            ->select('u', 'p')
            ->from(User::class, 'u')
            ->leftJoin('u.parent', 'p')
            ->andWhere('u.userType = :partnerType')
            ->setParameter('partnerType', UserType::Partner);

        if ('' !== $term) {
            $like = '%' . addcslashes($term, '%_\\') . '%';
            $qb->andWhere("(LOWER(u.firstname) LIKE :q OR LOWER(u.lastname) LIKE :q OR LOWER(u.email) LIKE :q OR u.phone LIKE :q OR LOWER(u.referralToken) LIKE :q OR LOWER(CONCAT(u.firstname, ' ', u.lastname)) LIKE :q)")
                ->setParameter('q', $like);
        }

        if ($parentFilter instanceof User) {
            $qb->andWhere('u.parent = :parent')->setParameter('parent', $parentFilter);
        }

        if (\in_array($statusFilter, ['active', 'inactive'], true)) {
            $qb->andWhere('u.isActive = :active')->setParameter('active', 'active' === $statusFilter);
        } elseif (!$hasFilters) {
            $qb->andWhere('u.isActive = :defaultActive')->setParameter('defaultActive', true);
        }

        /** @var list<User> $partners */
        $partners = $qb
            ->orderBy('u.lastname', 'ASC')
            ->addOrderBy('u.firstname', 'ASC')
            ->setMaxResults($hasFilters ? 200 : self::DEFAULT_LIMIT)
            ->getQuery()
            ->getResult();

        if ([] === $partners) {
            return [];
        }

        $partnerIds = array_map(static fn(User $u): int => (int) $u->getId(), $partners);

        // Comptage groupé des filleuls directs (niveau 1)
        $childrenRows = $this->em->createQueryBuilder()
            ->select('IDENTITY(c.parent) AS parentId, COUNT(c.id) AS cnt')
            ->from(User::class, 'c')
            ->andWhere('IDENTITY(c.parent) IN (:ids)')
            ->setParameter('ids', $partnerIds)
            ->groupBy('c.parent')
            ->getQuery()
            ->getArrayResult();

        $childrenMap = [];
        foreach ($childrenRows as $r) {
            $childrenMap[(int) $r['parentId']] = (int) $r['cnt'];
        }

        // Cumul groupé des commissions générées (hors annulées)
        $gainsRows = $this->em->createQueryBuilder()
            ->select('IDENTITY(com.user) AS userId, COALESCE(SUM(com.amount), 0) AS totalGains')
            ->from(Commission::class, 'com')
            ->andWhere('IDENTITY(com.user) IN (:ids)')
            ->andWhere('com.status <> :cancelled')
            ->setParameter('ids', $partnerIds)
            ->setParameter('cancelled', CommissionStatus::Cancelled)
            ->groupBy('com.user')
            ->getQuery()
            ->getArrayResult();


        $gainsMap = [];
        foreach ($gainsRows as $r) {
            $gainsMap[(int) $r['userId']] = (float) $r['totalGains'];
        }

        $rows = [];
        foreach ($partners as $partner) {
            $pid = (int) $partner->getId();
            $rows[] = [
                'id'             => $pid,
                'code'           => (string) $partner->getCode(),
                'name'           => $partner->getFullName(),
                'email'          => (string) $partner->getEmail(),
                'phone'          => (string) $partner->getPhone(),
                'referral_token' => (string) ($partner->getReferralToken() ?? '—'),
                'parent_name'    => $partner->getParent()?->getFullName(),
                'children_count' => $childrenMap[$pid] ?? 0,
                'total_gains'    => $gainsMap[$pid] ?? 0.0,
                'createdAt'      => $partner->getCreatedAt(),
                'isActive'       => $partner->isActive(),
            ];
        }

        return $rows;
    }

    public function createPartner(PartnerFormData $data): User
    {
        $email = mb_strtolower(trim((string) $data->email));
        $this->assertEmailUnique($email, null);

        $partner = (new User())
            ->setFirstname(trim((string) $data->firstname))
            ->setLastname(trim((string) $data->lastname))
            ->setEmail($email)
            ->setPhone($this->normalizePhone((string) $data->phone))
            ->setUserType(UserType::Partner)
            ->setParent($data->parent)
            ->setCode($this->uniqueCode('USR-'))
            ->setReferralToken($this->uniqueReferralToken((string) $data->firstname))
            ->setIsActive($data->isActive);

        $partner->setPassword($this->passwordHasher->hashPassword($partner, (string) $data->password));

        $this->em->persist($partner);
        $this->em->flush();

        return $partner;
    }

    public function updatePartner(User $partner, PartnerFormData $data): void
    {
        $email = mb_strtolower(trim((string) $data->email));
        $this->assertEmailUnique($email, $partner);

        if (null !== $data->parent) {
            if ($data->parent->getId() === $partner->getId()) {
                throw new \DomainException('Un partenaire ne peut pas être son propre sponsor.');
            }
            if ($this->isDescendantOf($data->parent, $partner)) {
                throw new \DomainException('Boucle généalogique interdite : ce sponsor fait déjà partie des filleuls de ce partenaire.');
            }
        }

        $partner
            ->setFirstname(trim((string) $data->firstname))
            ->setLastname(trim((string) $data->lastname))
            ->setEmail($email)
            ->setPhone($this->normalizePhone((string) $data->phone))
            ->setParent($data->parent)
            ->setIsActive($data->isActive);

        if (null === $partner->getReferralToken() || '' === $partner->getReferralToken()) {
            $partner->setReferralToken($this->uniqueReferralToken((string) $data->firstname));
        }

        if (null !== $data->password && '' !== trim((string) $data->password)) {
            $partner->setPassword($this->passwordHasher->hashPassword($partner, (string) $data->password));
        }

        $this->em->flush();
    }

    /**
     * Fiche généalogique détaillée d'un partenaire (filleuls directs & commissions récentes).
     *
     * @return array<string, mixed>
     */
    public function getPartnerDetail(User $partner): array
    {
        /** @var list<User> $directChildren */
        $directChildren = $this->em->getRepository(User::class)->findBy(
            ['parent' => $partner],
            ['createdAt' => 'DESC']
        );


        /** @var list<Commission> $commissions */
        $commissions = $this->em->createQueryBuilder()
            ->select('c', 'cur')
            ->from(Commission::class, 'c')
            ->join('c.currency', 'cur')
            ->andWhere('c.user = :partner')
            ->setParameter('partner', $partner)
            ->orderBy('c.createdAt', 'DESC')
            ->setMaxResults(30)
            ->getQuery()
            ->getResult();


        $totalEarned = 0.0;
        $totalPaid = 0.0;
        foreach ($commissions as $com) {
            if (CommissionStatus::Cancelled === $com->getStatus()) {
                continue;
            }
            $amt = (float) $com->getAmount();
            $totalEarned += $amt;
            if (CommissionStatus::Paid === $com->getStatus()) {
                $totalPaid += $amt;
            }
        }

        return [
            'partner'         => $partner,
            'direct_children' => $directChildren,
            'commissions'     => $commissions,
            'stats'           => [
                'children_count' => \count($directChildren),
                'total_earned'   => round($totalEarned, 2),
                'total_paid'     => round($totalPaid, 2),
                'pending_amount' => round(max(0.0, $totalEarned - $totalPaid), 2),
            ],
        ];
    }

    private function isDescendantOf(User $candidateParent, User $partner): bool
    {
        $cursor = $candidateParent->getParent();
        $visited = [];
        while (null !== $cursor && !isset($visited[(int) $cursor->getId()])) {
            if ($cursor->getId() === $partner->getId()) {
                return true;
            }
            $visited[(int) $cursor->getId()] = true;
            $cursor = $cursor->getParent();
        }

        return false;
    }

    private function assertEmailUnique(string $email, ?User $except): void
    {
        $qb = $this->em->createQueryBuilder()
            ->select('COUNT(u.id)')
            ->from(User::class, 'u')
            ->andWhere('LOWER(u.email) = :email')
            ->setParameter('email', $email);

        if (null !== $except) {
            $qb->andWhere('u.id <> :except')->setParameter('except', $except->getId());
        }

        if ((int) $qb->getQuery()->getSingleScalarResult() > 0) {
            throw new \DomainException('Cette adresse email est déjà attribuée à un autre compte.');
        }
    }
    private function normalizePhone(string $phone): string
    {
        return substr((string) preg_replace('/[^\d+]/', '', $phone), 0, 30);
    }
    private function uniqueCode(string $prefix): string
    {
        $alphabet = 'ABCDEFGHJKMNPQRSTVWXYZ23456789';
        $repo = $this->em->getRepository(User::class);
        for ($i = 0; $i < 15; ++$i) {
            $code = $prefix;
            for ($j = 0; $j < 8; ++$j) {
                $code .= $alphabet[random_int(0, \strlen($alphabet) - 1)];
            }
            if (null === $repo->findOneBy(['code' => $code])) {
                return $code;
            }
        }
        throw new \RuntimeException('Impossible de générer un code utilisateur unique.');
    }
    private function uniqueReferralToken(string $seed): string
    {
        $clean = strtoupper(substr((string) preg_replace('/[^A-Za-z]/', '', $seed), 0, 3));
        $clean = str_pad($clean, 3, 'X');
        $repo = $this->em->getRepository(User::class);

        for ($i = 0; $i < 30; ++$i) {
            $token = sprintf('MDT%s%03d', $clean, random_int(100, 999));
            if (null === $repo->findOneBy(['referralToken' => $token])) {
                return $token;
            }
        }

        throw new \RuntimeException('Impossible de générer un code de parrainage unique.');
    }
}
