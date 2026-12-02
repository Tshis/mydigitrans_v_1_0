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

    public const ENTITY_LABELS = [
        'Ticket'         => 'Billet passager',
        'Reservation'    => 'Réservation',
        'Shipment'       => 'Colis / Fret',
        'CashSession'    => 'Session de caisse',
        'CashRegister'   => 'Guichet / Caisse',
        'Expense'        => 'Dépense',
        'FundTransfer'   => 'Transfert de fonds',
        'AgencyPayment'  => 'Paiement',
        'Refund'         => 'Remboursement',
        'Trip'           => 'Voyage / Départ',
        'Route'          => 'Trajet / Ligne',
        'Fare'           => 'Tarif',
        'Bus'            => 'Bus / Véhicule',
        'BusDocument'    => 'Document de bord',
        'BusMaintenance' => 'Maintenance / Panne',
        'Agency'         => 'Paramètres Agence',
        'Branch'         => 'Succursale',
        'User'           => 'Utilisateur / Agent',
        'Role'           => 'Fonction / Rôle',
        'ExchangeRate'   => 'Taux de change',
        'CurrencyAgency' => 'Devise agence',
    ];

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
     * @return array{logs: list<AuditLog>, users: list<User>, action_choices: array<string, string>, entity_choices: array<string, string>}
     */
    public function listAgencyAuditLogs(Agency $agency, array $filters): array
    {
        $qb = $this->em->createQueryBuilder()
            ->select('al', 'u')
            ->from(AuditLog::class, 'al')
            ->join('al.user', 'u')
            ->andWhere('u.agency = :agency')
            ->setParameter('agency', $agency)
            ->orderBy('al.createdAt', 'DESC')
            ->setMaxResults(200);

        if (!empty($filters['user_id'])) {
            $qb->andWhere('u.id = :userId')->setParameter('userId', (int) $filters['user_id']);
        }
        if (!empty($filters['action'])) {
            $qb->andWhere('al.action = :action')->setParameter('action', (string) $filters['action']);
        }
        if (!empty($filters['entity'])) {
            $qb->andWhere('al.entityName = :entity')->setParameter('entity', (string) $filters['entity']);
        }
        if (!empty($filters['date_from']) && ($from = \DateTimeImmutable::createFromFormat('Y-m-d', (string) $filters['date_from']))) {
            $qb->andWhere('al.createdAt >= :from')->setParameter('from', $from->setTime(0, 0));
        }
        if (!empty($filters['date_to']) && ($to = \DateTimeImmutable::createFromFormat('Y-m-d', (string) $filters['date_to']))) {
            $qb->andWhere('al.createdAt < :to')->setParameter('to', $to->modify('+1 day')->setTime(0, 0));
        }

        $entityRows = $this->em->createQueryBuilder()
            ->select('DISTINCT al.entityName AS name')
            ->from(AuditLog::class, 'al')
            ->join('al.user', 'u')
            ->andWhere('u.agency = :agency')
            ->setParameter('agency', $agency)
            ->orderBy('al.entityName', 'ASC')
            ->getQuery()
            ->getArrayResult();

        $actionChoices = [];
        foreach (AuditAction::cases() as $act) {
            $actionChoices[$act->value] = $this->translateAction($act->value);
        }

        $entityChoices = [];
        foreach (array_column($entityRows, 'name') as $ent) {
            $entityChoices[(string) $ent] = $this->translateEntity((string) $ent);
        }

        return [
            'logs'           => $qb->getQuery()->getResult(),
            'users'          => $this->em->getRepository(User::class)->findBy(['agency' => $agency], ['firstname' => 'ASC']),
            'action_choices' => $actionChoices,
            'entity_choices' => $entityChoices,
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
     * Retourne les logs d'audit formatés pour la console Plateforme.
     *
     * @return list<array<string, mixed>>
     */
    public function listPlatformLogs(int $limit = 200): array
    {
        /** @var list<AuditLog> $logs */
        $logs = $this->em->createQueryBuilder()
            ->select('a', 'u')
            ->from(AuditLog::class, 'a')
            ->leftJoin('a.user', 'u')
            ->orderBy('a.createdAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $this->formatLogs($logs);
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
