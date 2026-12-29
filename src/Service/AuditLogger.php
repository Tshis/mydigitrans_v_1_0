<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Agency;
use App\Entity\AuditLog;
use App\Entity\User;
use App\Enum\AuditAction;
use App\Enum\DeviceType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Service central de traçabilité légère et d'audit de sécurité (AuditLog).
 */
final class AuditLogger
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly RequestStack $requestStack,
        private readonly Security $security,
    ) {}


    public const ACTION_LABELS = [
        'create'  => 'Création',
        'update'  => 'Modification',
        'delete'  => 'Suppression',
        'cancel'  => 'Annulation',
        'login'   => 'Connexion',
        'logout'  => 'Déconnexion',
        'approve' => 'Validation',
        'reject'  => 'Rejet',
    ];

    public const AGENCY_ENTITIES = [
        'Ticket'         => 'Billet passager',
        'Reservation'    => 'Réservation',
        'Shipment'       => 'Colis / Fret',
        'CashSession'    => 'Session de caisse',
        'CashRegister'   => 'Guichet / Caisse',
        'Expense'        => 'Dépense',
        'FundTransfer'   => 'Transfert de fonds',
        'AgencyPayment'  => 'Paiement agence',
        'Refund'         => 'Remboursement',
        'Trip'           => 'Voyage / Départ',
        'Route'          => 'Trajet / Ligne',
        'Fare'           => 'Tarif',
        'Bus'            => 'Bus / Véhicule',
        'BusDocument'    => 'Document de bord',
        'BusMaintenance' => 'Maintenance / Panne',
        'Agency'         => 'Profil Compagnie',
        'Branch'         => 'Succursale',
        'ExchangeRate'   => 'Taux de change',
        'CurrencyAgency' => 'Devise agence',
        'User'           => 'Personnel / Agent',
        'Role'           => 'Fonction / Rôle',
    ];

    public const PLATFORM_ENTITIES = [
        'Agency'                     => 'Compagnie / Agence',
        'Subscription'               => 'Abonnement SaaS',
        'SubscriptionPlan'           => 'Forfait / Plan SaaS',
        'PlatformDiscount'           => 'Promotion / Remise',
        'Invoice'                    => 'Facture Plateforme',
        'PlatformFeeRule'            => 'Règle de commission',
        'Commission'                 => 'Commission MLM',
        'CommissionPayment'          => 'Paiement commission',
        'PlatformCashSession'        => 'Session de caisse (Plateforme)',
        'PlatformCashRegister'       => 'Caisse centrale (Plateforme)',
        'PlatformFinancialOperation' => 'Opération Grand Livre',
        'PlatformExpense'            => 'Dépense Plateforme',
        'PlatformBranch'             => 'Direction / Succursale Plateforme',
        'City'                       => 'Ville / Escale',
        'Currency'                   => 'Devise internationale',
        'User'                       => 'Utilisateur / Partenaire / Admin',
        'Role'                       => 'Rôle Plateforme',
    ];

    public const ENTITY_LABELS = self::AGENCY_ENTITIES + self::PLATFORM_ENTITIES;

    public function translateAction(string $action): string
    {
        return self::ACTION_LABELS[$action] ?? ucfirst($action);
    }

    public function translateEntity(string $entity): string
    {
        return self::ENTITY_LABELS[$entity] ?? $entity;
    }

    /**
     * @param array{user_id?: ?int, action?: ?string, entity?: ?string, date_from?: ?string, date_to?: ?string} $filters
     * @return array{logs: list<AuditLog>, users: list<User>, action_choices: array<string, string>, entity_choices: array<string, string>, has_filters: bool}
     */
    public function listAgencyAuditLogs(Agency $agency, array $filters): array
    {
        $hasFilters = !empty($filters['user_id'])
            || !empty($filters['action'])
            || !empty($filters['entity'])
            || !empty($filters['date_from'])
            || !empty($filters['date_to']);

        $allowedEntityKeys = array_keys(self::AGENCY_ENTITIES);

        $qb = $this->em->createQueryBuilder()
            ->select('al', 'u')
            ->from(AuditLog::class, 'al')
            ->join('al.user', 'u')
            ->andWhere('u.agency = :agency')
            ->andWhere('u.userType = :agencyType')
            ->andWhere('al.entityName IN (:allowedEntities)')
            ->setParameter('agency', $agency)
            ->setParameter('agencyType', \App\Enum\UserType::Agency)
            ->setParameter('allowedEntities', $allowedEntityKeys)
            ->orderBy('al.createdAt', 'DESC')
            ->addOrderBy('al.id', 'DESC')
            ->setMaxResults($hasFilters ? 200 : 50);

        if (!empty($filters['user_id'])) {
            $qb->andWhere('u.id = :userId')->setParameter('userId', (int) $filters['user_id']);
        }
        if (!empty($filters['action'])) {
            $qb->andWhere('al.action = :action')->setParameter('action', (string) $filters['action']);
        }
        if (!empty($filters['entity']) && isset(self::AGENCY_ENTITIES[$filters['entity']])) {
            $qb->andWhere('al.entityName = :entity')->setParameter('entity', (string) $filters['entity']);
        }
        if (!empty($filters['date_from']) && ($from = \DateTimeImmutable::createFromFormat('Y-m-d', (string) $filters['date_from']))) {
            $qb->andWhere('al.createdAt >= :from')->setParameter('from', $from->setTime(0, 0));
        }
        if (!empty($filters['date_to']) && ($to = \DateTimeImmutable::createFromFormat('Y-m-d', (string) $filters['date_to']))) {
            $qb->andWhere('al.createdAt < :to')->setParameter('to', $to->modify('+1 day')->setTime(0, 0));
        }

        // Actions distinctes réellement enregistrées pour cette agence uniquement
        $actionRows = $this->em->createQueryBuilder()
            ->select('DISTINCT al.action AS act')
            ->from(AuditLog::class, 'al')
            ->join('al.user', 'u')
            ->andWhere('u.agency = :agency')
            ->andWhere('u.userType = :agencyType')
            ->andWhere('al.entityName IN (:allowedEntities)')
            ->setParameter('agency', $agency)
            ->setParameter('agencyType', \App\Enum\UserType::Agency)
            ->setParameter('allowedEntities', $allowedEntityKeys)
            ->getQuery()
            ->getArrayResult();

        $actionChoices = [];
        foreach (array_column($actionRows, 'act') as $act) {
            $actVal = $act instanceof \BackedEnum ? $act->value : (string) $act;
            $actionChoices[$actVal] = $this->translateAction($actVal);
        }
        asort($actionChoices);

        // Entités distinctes réellement enregistrées pour cette agence uniquement
        $entityRows = $this->em->createQueryBuilder()
            ->select('DISTINCT al.entityName AS name')
            ->from(AuditLog::class, 'al')
            ->join('al.user', 'u')
            ->andWhere('u.agency = :agency')
            ->andWhere('u.userType = :agencyType')
            ->andWhere('al.entityName IN (:allowedEntities)')
            ->setParameter('agency', $agency)
            ->setParameter('agencyType', \App\Enum\UserType::Agency)
            ->setParameter('allowedEntities', $allowedEntityKeys)
            ->getQuery()
            ->getArrayResult();

        $entityChoices = [];
        foreach (array_column($entityRows, 'name') as $ent) {
            $key = (string) $ent;
            if (isset(self::AGENCY_ENTITIES[$key])) {
                $entityChoices[$key] = self::AGENCY_ENTITIES[$key];
            }
        }
        asort($entityChoices);

        return [
            'logs'           => $qb->getQuery()->getResult(),
            'users'          => $this->em->getRepository(User::class)->findBy(['agency' => $agency, 'userType' => \App\Enum\UserType::Agency], ['firstname' => 'ASC']),
            'action_choices' => $actionChoices,
            'entity_choices' => $entityChoices,
            'has_filters'    => $hasFilters,
        ];
    }



    /**
     * @param list<AuditLog> $logs
     * @return list<array<string, mixed>>
     */
    private function formatLogs(array $logs): array
    {
        $out = [];
        foreach ($logs as $log) {
            $user = $log->getUser();
            $actVal = $log->getAction()->value;
            $entVal = (string) $log->getEntityName();
            $out[] = [
                'id'           => $log->getId(),
                'user_name'    => $user instanceof User ? ($user->getFullName() ?: $user->getEmail()) : 'Système / Anonyme',
                'user_email'   => $user?->getEmail() ?? '-',
                'agency_name'  => $user?->getAgency()?->getName(),
                'action'       => $actVal,
                'action_label' => $this->translateAction($actVal),
                'entityName'   => $entVal,
                'entity_label' => $this->translateEntity($entVal),
                'entityId'     => $log->getEntityId(),
                'oldValues'    => $log->getOldValues() ?? [],
                'newValue'     => $log->getNewValues() ?? [],
                'device_type'  => $log->getDeviceType()->value,
                'user_agent'   => $log->getUserAgent() ?? 'Inconnu',
                'ipAddress'    => $log->getIpAddress() ?? '0.0.0.0',
                'createdAt'    => $log->getCreatedAt(),
            ];
        }

        return $out;
    }




    //===  


    /**
     * Enregistre une entrée d'audit compacte (uniquement le delta des champs critiques).
     *
     * @param array<string, mixed>|null $oldValues
     * @param array<string, mixed>|null $newValues
     */
    public function log(
        AuditAction $action,
        string $entityName,
        ?int $entityId = null,
        ?array $oldValues = null,
        ?array $newValues = null,
        ?User $actor = null,
        bool $flush = true,
    ): AuditLog {
        $resolvedUser = $actor;
        if (!$resolvedUser instanceof User) {
            $securityUser = $this->security->getUser();
            if ($securityUser instanceof User) {
                $resolvedUser = $securityUser;
            }
        }

        // Utilise getMainRequest() pour éviter les sous-requêtes internes
        $request = $this->requestStack->getMainRequest() ?? $this->requestStack->getCurrentRequest();
        $rawUa = (string) ($request?->headers->get('User-Agent') ?? '');
        $ipAddress = $request?->getClientIp();

        // Ne conserver que les clés qui ont réellement changé
        if (null !== $oldValues && null !== $newValues) {
            $diffOld = [];
            $diffNew = [];
            foreach ($newValues as $key => $val) {
                if (!\array_key_exists($key, $oldValues) || $oldValues[$key] !== $val) {
                    $diffOld[$key] = $oldValues[$key] ?? null;
                    $diffNew[$key] = $val;
                }
            }
            $oldValues = [] !== $diffOld ? $diffOld : null;
            $newValues = [] !== $diffNew ? $diffNew : null;
        }

        $audit = new AuditLog();
        $audit->setUser($resolvedUser)
            ->setAction($action)
            ->setEntityName($entityName)
            ->setEntityId($entityId)
            ->setOldValues([] !== $oldValues ? $oldValues : null)
            ->setNewValues([] !== $newValues ? $newValues : null)
            ->setIpAddress(null !== $ipAddress ? mb_substr($ipAddress, 0, 45) : null)
            ->setDeviceType($this->detectDeviceType($request, $rawUa))
            ->setUserAgent('' !== $rawUa ? $this->summarizeUserAgent($rawUa) : null);

        $this->em->persist($audit);

        if ($flush) {
            $this->em->flush();
        }

        return $audit;
    }

    /**
     * Retourne les logs d'audit formatés et filtrés pour la console Plateforme (Top 50 par défaut, 200 avec filtre).
     * La plateforme a une visibilité globale sur tous les scopes (Plateforme, Agences, Partenaires).
     *
     * @param array{scope?: ?string, user?: ?User, action?: ?string, entity?: ?string, date_from?: ?string, date_to?: ?string} $filters
     * @return array{
     *     logs: list<array<string, mixed>>,
     *     action_choices: array<string, string>,
     *     entity_choices: array<string, string>,
     *     has_filters: bool
     * }
     */
    public function listPlatformLogs(array $filters = []): array
    {
        $scopeFilter = trim((string) ($filters['scope'] ?? ''));
        $userFilter = $filters['user'] ?? null;
        $actionFilter = trim((string) ($filters['action'] ?? ''));
        $entityFilter = trim((string) ($filters['entity'] ?? ''));
        $fromFilter = trim((string) ($filters['date_from'] ?? ''));
        $toFilter = trim((string) ($filters['date_to'] ?? ''));

        $hasFilters = '' !== $scopeFilter || ($userFilter instanceof User) || '' !== $actionFilter || '' !== $entityFilter || '' !== $fromFilter || '' !== $toFilter;

        $qb = $this->em->createQueryBuilder()
            ->select('a', 'u', 'ag')
            ->from(AuditLog::class, 'a')
            ->leftJoin('a.user', 'u')
            ->leftJoin('u.agency', 'ag')
            ->orderBy('a.createdAt', 'DESC')
            ->addOrderBy('a.id', 'DESC')
            ->setMaxResults($hasFilters ? 200 : 50);

        if ('platform' === $scopeFilter) {
            $qb->andWhere('u.userType = :uType')->setParameter('uType', \App\Enum\UserType::Platform);
        } elseif ('agency' === $scopeFilter) {
            $qb->andWhere('u.userType = :uType')->setParameter('uType', \App\Enum\UserType::Agency);
        } elseif ('partner' === $scopeFilter) {
            $qb->andWhere('u.userType = :uType')->setParameter('uType', \App\Enum\UserType::Partner);
        }

        if ($userFilter instanceof User) {
            $qb->andWhere('a.user = :u')->setParameter('u', $userFilter);
        }
        if ('' !== $actionFilter && null !== ($enumAction = AuditAction::tryFrom($actionFilter))) {
            $qb->andWhere('a.action = :act')->setParameter('act', $enumAction);
        }
        if ('' !== $entityFilter) {
            $qb->andWhere('a.entityName = :ent')->setParameter('ent', $entityFilter);
        }
        if ('' !== $fromFilter && ($from = \DateTimeImmutable::createFromFormat('Y-m-d', $fromFilter))) {
            $qb->andWhere('a.createdAt >= :from')->setParameter('from', $from->setTime(0, 0, 0));
        }
        if ('' !== $toFilter && ($to = \DateTimeImmutable::createFromFormat('Y-m-d', $toFilter))) {
            $qb->andWhere('a.createdAt < :to')->setParameter('to', $to->modify('+1 day')->setTime(0, 0, 0));
        }

        /** @var list<AuditLog> $logs */
        $logs = $qb->getQuery()->getResult();

        $actionChoices = [];
        foreach (AuditAction::cases() as $act) {
            $actionChoices[$act->value] = $this->translateAction($act->value);
        }
        asort($actionChoices);

        $baseCatalog = match ($scopeFilter) {
            'platform' => self::PLATFORM_ENTITIES,
            'agency'   => self::AGENCY_ENTITIES,
            'partner'  => ['User' => 'Compte Partenaire', 'CommissionPayment' => 'Paiement commission'],
            default    => self::ENTITY_LABELS,
        };

        $entityRows = $this->em->createQueryBuilder()
            ->select('DISTINCT al.entityName AS name')
            ->from(AuditLog::class, 'al')
            ->getQuery()
            ->getArrayResult();

        $entityChoices = [];
        foreach (array_column($entityRows, 'name') as $ent) {
            $key = (string) $ent;
            if (isset($baseCatalog[$key])) {
                $entityChoices[$key] = $baseCatalog[$key];
            } elseif ('' === $scopeFilter) {
                $entityChoices[$key] = $this->translateEntity($key);
            }
        }
        asort($entityChoices);

        return [
            'logs'           => $this->formatLogs($logs),
            'action_choices' => $actionChoices,
            'entity_choices' => $entityChoices,
            'has_filters'    => $hasFilters,
        ];
    }



    /**
     * Retourne une entrée d'audit formatée pour inspection détaillée.
     *
     * @return array<string, mixed>|null
     */
    public function findPlatformAuditLog(int $id): ?array
    {
        $log = $this->em->createQueryBuilder()
            ->select('a', 'u')
            ->from(AuditLog::class, 'a')
            ->leftJoin('a.user', 'u')
            ->andWhere('a.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->getOneOrNullResult();

        if (!$log instanceof AuditLog) {
            return null;
        }

        return $this->formatLogs([$log])[0];
    }





    public function findAgencyAuditLog(Agency $agency, int $id): ?AuditLog
    {
        return $this->em->createQueryBuilder()
            ->select('al', 'u')
            ->from(AuditLog::class, 'al')
            ->join('al.user', 'u')
            ->andWhere('u.agency = :agency')
            ->andWhere('al.id = :id')
            ->setParameter('agency', $agency)
            ->setParameter('id', $id)
            ->getQuery()
            ->getOneOrNullResult();
    }




    private function detectDeviceType(?Request $request, string $rawUa): DeviceType
    {
        if (null !== $request && 'pos' === strtolower((string) $request->headers->get('X-Device-Type', ''))) {
            return DeviceType::Pos;
        }

        $ua = strtolower($rawUa);
        if (str_contains($ua, 'pos') || str_contains($ua, 'sunmi') || str_contains($ua, 'pax')) {
            return DeviceType::Pos;
        }

        if (1 === preg_match('/android|iphone|ipad|ipod|mobile|blackberry|windows phone/i', $ua)) {
            return DeviceType::Mobile;
        }

        return DeviceType::Desktop;
    }

    /**
     * Compacte la chaîne User-Agent (ex: "Chrome / Windows" ou "Safari / iPhone") pour économiser l'espace DB.
     */
    private function summarizeUserAgent(string $rawUa): string
    {
        $browser = match (true) {
            str_contains($rawUa, 'Edg/')     => 'Edge',
            str_contains($rawUa, 'OPR/'), str_contains($rawUa, 'Opera') => 'Opera',
            str_contains($rawUa, 'Chrome/')  => 'Chrome',
            str_contains($rawUa, 'Firefox/') => 'Firefox',
            str_contains($rawUa, 'Safari/') && !str_contains($rawUa, 'Chrome') => 'Safari',
            default                          => 'Navigateur',
        };

        $os = match (true) {
            str_contains($rawUa, 'Windows') => 'Windows',
            str_contains($rawUa, 'Android') => 'Android',
            str_contains($rawUa, 'iPhone')  => 'iPhone',
            str_contains($rawUa, 'iPad')    => 'iPad',
            str_contains($rawUa, 'Mac OS')  => 'macOS',
            str_contains($rawUa, 'Linux')   => 'Linux',
            default                         => 'Autre OS',
        };

        return sprintf('%s / %s', $browser, $os);
    }
}
