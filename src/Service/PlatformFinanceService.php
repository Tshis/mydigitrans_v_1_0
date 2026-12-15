<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Currency;
use App\Entity\Invoice;
use App\Entity\PlatformBranch;
use App\Entity\PlatformCashRegister;
use App\Entity\PlatformCashSession;
use App\Entity\PlatformExpense;
use App\Entity\PlatformFinancialOperation;
use App\Entity\User;
use App\Enum\ActiveStatus;
use App\Enum\CashSessionStatus;
use App\Enum\ExpenseStatus;
use App\Enum\FlowType;
use App\Enum\PlatformBranchStatus;
use App\Enum\PlatformOperationType;
use App\Enum\PlatformReferenceType;
use Doctrine\ORM\EntityManagerInterface;

final class PlatformFinanceService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PlatformSubscriptionService $subscriptionService,
    ) {}


    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function getOverview(array $filters = []): array
    {
        $now = new \DateTimeImmutable();
        $monthStart = $now->modify('first day of this month')->setTime(0, 0, 0);
        $nextMonthStart = $now->modify('first day of next month')->setTime(0, 0, 0);

        // 1. KPIs du Grand Livre Central
        $totalInAllTime = (float) ($this->em->createQueryBuilder()
            ->select('COALESCE(SUM(op.amount), 0)')
            ->from(PlatformFinancialOperation::class, 'op')
            ->andWhere('op.type = :in')
            ->setParameter('in', FlowType::In)
            ->getQuery()
            ->getSingleScalarResult() ?? 0);

        $totalOutAllTime = (float) ($this->em->createQueryBuilder()
            ->select('COALESCE(SUM(op.amount), 0)')
            ->from(PlatformFinancialOperation::class, 'op')
            ->andWhere('op.type = :out')
            ->setParameter('out', FlowType::Out)
            ->getQuery()
            ->getSingleScalarResult() ?? 0);

        $vaultTotal = round($totalInAllTime - $totalOutAllTime, 2);

        $monthlyIn = (float) ($this->em->createQueryBuilder()
            ->select('COALESCE(SUM(op.amount), 0)')
            ->from(PlatformFinancialOperation::class, 'op')
            ->andWhere('op.type = :in')
            ->andWhere('op.createdAt >= :mStart')
            ->andWhere('op.createdAt < :mEnd')
            ->setParameter('in', FlowType::In)
            ->setParameter('mStart', $monthStart)
            ->setParameter('mEnd', $nextMonthStart)
            ->getQuery()
            ->getSingleScalarResult() ?? 0);

        $monthlyExpense = (float) ($this->em->createQueryBuilder()
            ->select('COALESCE(SUM(op.amount), 0)')
            ->from(PlatformFinancialOperation::class, 'op')
            ->andWhere('op.type = :out')
            ->andWhere('op.operationType = :exp')
            ->andWhere('op.createdAt >= :mStart')
            ->andWhere('op.createdAt < :mEnd')
            ->setParameter('out', FlowType::Out)
            ->setParameter('exp', PlatformOperationType::Expense)
            ->setParameter('mStart', $monthStart)
            ->setParameter('mEnd', $nextMonthStart)
            ->getQuery()
            ->getSingleScalarResult() ?? 0);

        // 2. Onglet 2 : Registre des Sessions de Caisse (Actives par défaut, Top 25 filtrable)
        $sessionStatusFilter = trim((string) ($filters['session_status'] ?? 'opened'));
        $sessionAgentUser = $filters['session_agent_user'] ?? null;
        $sessionFromFilter = trim((string) ($filters['session_from'] ?? ''));
        $sessionToFilter = trim((string) ($filters['session_to'] ?? ''));
        $hasSessionFilters = 'opened' !== $sessionStatusFilter || '' !==  $sessionAgentUser || '' !== $sessionFromFilter || '' !== $sessionToFilter;

        $sessQb = $this->em->createQueryBuilder()
            ->select('s', 'r', 'b', 'u')
            ->from(PlatformCashSession::class, 's')
            ->join('s.platformCashRegister', 'r')
            ->join('s.platformBranch', 'b')
            ->join('s.openedBy', 'u')
            ->orderBy('s.openedAt', 'DESC')
            ->addOrderBy('s.id', 'DESC')
            ->setMaxResults(25);

        if ('all' !== $sessionStatusFilter && '' !== $sessionStatusFilter && null !== ($enumSessStatus = CashSessionStatus::tryFrom($sessionStatusFilter))) {
            $sessQb->andWhere('s.status = :sStatus')->setParameter('sStatus', $enumSessStatus);
        }

        if ($sessionAgentUser instanceof User) {
            $sessQb->andWhere('s.openedBy = :sAgent')->setParameter('sAgent', $sessionAgentUser);
        }
        if ('' !== $sessionFromFilter) {
            $sessQb->andWhere('s.openedAt >= :sFrom')->setParameter('sFrom', new \DateTimeImmutable($sessionFromFilter . ' 00:00:00'));
        }
        if ('' !== $sessionToFilter) {
            $sessQb->andWhere('s.openedAt <= :sTo')->setParameter('sTo', new \DateTimeImmutable($sessionToFilter . ' 23:59:59'));
        }

        /** @var list<PlatformCashSession> $sessions */
        $sessions = $sessQb->getQuery()->getResult();
        $sessionsList = [];

        foreach ($sessions as $s) {
            $regCode = (string) ($s->getPlatformCashRegister()?->getCode() ?? '—');
            $sessionsList[] = [
                'id'                       => (int) $s->getId(),
                'register_code'            => $regCode,
                'register_name'            => (string) ($s->getPlatformCashRegister()?->getName() ?? ''),
                'branch_name'              => (string) ($s->getPlatformBranch()?->getName() ?? '—'),
                'openedBy'                 => $s->getOpenedBy()?->getFullName() ?? '—',
                'openedAt'                 => $s->getOpenedAt(),
                'closedAt'                 => $s->getClosedAt(),
                'status'                   => $s->getStatus()->value,
                'is_admin_session'         => 'REG-CENTRAL-USD' === $regCode,
                'openingBalanceDeclared'   => (float) $s->getOpeningBalanceDeclared(),
                'closingBalanceExpected'   => (float) ($s->getClosingBalanceExpected() ?? $s->getOpeningBalanceExpected()),
                'closingBalanceDeclared'   => (float) ($s->getClosingBalanceDeclared() ?? $s->getOpeningBalanceDeclared()),
                'closingBalanceDifference' => (float) ($s->getClosingBalanceDifference() ?? 0),
                'currency'                 => (string) ($s->getPlatformCashRegister()?->getCurrency()?->getCode() ?? 'USD'),
            ];
        }

        // 3. Onglet 1 : Journal des Mouvements Financiers (Top 25 filtrable)
        $opTypeFilter = trim((string) ($filters['op_flow'] ?? ''));
        $opNatureFilter = trim((string) ($filters['op_nature'] ?? ''));
        $opFromFilter = trim((string) ($filters['op_from'] ?? ''));
        $opToFilter = trim((string) ($filters['op_to'] ?? ''));
        $hasOpFilters = '' !== $opTypeFilter || '' !== $opNatureFilter || '' !== $opFromFilter || '' !== $opToFilter;

        $opQb = $this->em->createQueryBuilder()
            ->select('op', 'cur', 'u')
            ->from(PlatformFinancialOperation::class, 'op')
            ->join('op.currency', 'cur')
            ->join('op.createdBy', 'u')
            ->orderBy('op.createdAt', 'DESC')
            ->addOrderBy('op.id', 'DESC')
            ->setMaxResults(25);

        if ('' !== $opTypeFilter && null !== ($enumFlow = FlowType::tryFrom($opTypeFilter))) {
            $opQb->andWhere('op.type = :fType')->setParameter('fType', $enumFlow);
        }
        if ('' !== $opNatureFilter && null !== ($enumOpNature = PlatformOperationType::tryFrom($opNatureFilter))) {
            $opQb->andWhere('op.operationType = :oNature')->setParameter('oNature', $enumOpNature);
        }
        if ('' !== $opFromFilter) {
            $opQb->andWhere('op.createdAt >= :oFrom')->setParameter('oFrom', new \DateTimeImmutable($opFromFilter . ' 00:00:00'));
        }
        if ('' !== $opToFilter) {
            $opQb->andWhere('op.createdAt <= :oTo')->setParameter('oTo', new \DateTimeImmutable($opToFilter . ' 23:59:59'));
        }

        /** @var list<PlatformFinancialOperation> $operations */
        $operations = $opQb->getQuery()->getResult();
        $operationsList = [];

        foreach ($operations as $op) {
            $operationsList[] = [
                'id'            => (int) $op->getId(),
                'operationType' => $op->getOperationType()->value,
                'type'          => $op->getType()->value,
                'referenceType' => $op->getReferenceType()->value,
                'referenceId'   => (int) ($op->getReferenceId() ?? 0),
                'amount'        => (float) $op->getAmount(),
                'currency'      => (string) ($op->getCurrency()?->getCode() ?? 'USD'),
                'createdAt'     => $op->getCreatedAt(),
                'createdBy'     => $op->getCreatedBy()?->getFullName() ?? 'Système',
                'description'   => (string) ($op->getDescription() ?? '—'),
            ];
        }

        return [
            'cash_summary' => [
                'vault_total'   => $vaultTotal,
                'monthly_in'    => $monthlyIn,
                'expense_total' => $monthlyExpense,
            ],
            'sessions_list'   => $sessionsList,
            'operations_list' => $operationsList,
            'session_filters' => [
                'has_active' => $hasSessionFilters,
                'status'     => $sessionStatusFilter,
                'agent'      =>  $sessionAgentUser,
                'from'       => $sessionFromFilter,
                'to'         => $sessionToFilter,
            ],
            'op_filters'      => [
                'has_active' => $hasOpFilters,
                'flow'       => $opTypeFilter,
                'nature'     => $opNatureFilter,
                'from'       => $opFromFilter,
                'to'         => $opToFilter,
            ],
        ];
    }


    /**
     * Récupère une session de caisse ouverte en USD (ou initialise automatiquement
     * la succursale centrale + caisse + session ouverte si aucune n'existe encore).
     */
    public function getOrCreateDefaultOpenSession(User $actor): PlatformCashSession
    {
        $managedActor = null !== $actor->getId()
            ? ($this->em->find(User::class, (int) $actor->getId()) ?? $actor)
            : $actor;

        $openSession = $this->em->createQueryBuilder()
            ->select('s', 'r', 'c')
            ->from(PlatformCashSession::class, 's')
            ->join('s.platformCashRegister', 'r')
            ->join('r.currency', 'c')
            ->andWhere('s.status = :opened')
            ->setParameter('opened', CashSessionStatus::Opened)
            ->orderBy('s.openedAt', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        if ($openSession instanceof PlatformCashSession) {
            return $openSession;
        }

        $usd = $this->em->getRepository(Currency::class)->findOneBy(['code' => 'USD'])
            ?? $this->em->getRepository(Currency::class)->findOneBy([], ['id' => 'ASC']);

        if (!$usd instanceof Currency) {
            throw new \DomainException('Aucune devise configurée dans le catalogue système.');
        }

        $branch = $this->em->getRepository(PlatformBranch::class)->findOneBy(
            ['status' => PlatformBranchStatus::Active],
            ['id' => 'ASC']
        );

        if (!$branch instanceof PlatformBranch) {
            $branch = (new PlatformBranch())
                ->setName('Siège Central MyDigitrans')
                ->setCity('Kinshasa')
                ->setAddress('Direction Générale SaaS')
                ->setStatus(PlatformBranchStatus::Active)
                ->setCreatedBy($managedActor);
            $this->em->persist($branch);
        }

        $register = $this->em->getRepository(PlatformCashRegister::class)->findOneBy(
            ['status' => ActiveStatus::Active],
            ['id' => 'ASC']
        );

        if (!$register instanceof PlatformCashRegister) {
            $register = (new PlatformCashRegister())
                ->setPlatformBranch($branch)
                ->setName('Coffre Central USD')
                ->setCode('REG-CENTRAL-USD')
                ->setCurrency($usd)
                ->setStatus(ActiveStatus::Active)
                ->setCreatedBy($managedActor);
            $this->em->persist($register);
        }

        $session = (new PlatformCashSession())
            ->setPlatformCashRegister($register)
            ->setPlatformBranch($branch)
            ->setOpenedBy($managedActor)
            ->setStatus(CashSessionStatus::Opened)
            ->setOpeningBalanceExpected('0.00')
            ->setOpeningBalanceDeclared('0.00')
            ->setOpenBalanceDifference('0.00')
            ->setOpeningNote('Ouverture automatique du coffre central.');

        $this->em->persist($session);
        $this->em->flush();

        return $session;
    }

    /**
     * Enregistre une recette (IN) dans le Grand Livre et solde la facture liée si applicable.
     */
    public function recordDeposit(
        User $actor,
        PlatformOperationType $operationType,
        ?Invoice $invoice,
        float $amount,
        string $description
    ): PlatformFinancialOperation {
        $amount = round($amount, 2);
        if ($amount <= 0.0) {
            throw new \DomainException('Le montant encaissé doit être strictement supérieur à 0.');
        }

        $managedActor = null !== $actor->getId()
            ? ($this->em->find(User::class, (int) $actor->getId()) ?? $actor)
            : $actor;

        $session = $this->getOrCreateDefaultOpenSession($managedActor);
        $currency = $invoice?->getCurrency()
            ?? $session->getPlatformCashRegister()?->getCurrency();

        if (!$currency instanceof Currency) {
            throw new \DomainException('Impossible de déterminer la devise de l\'écriture.');
        }

        if ($invoice instanceof Invoice && PlatformOperationType::SubscriptionPayment === $operationType) {
            $this->subscriptionService->recordInstallmentPayment(
                $managedActor,
                $invoice,
                $amount,
                'cash'
            );
        }

        $op = (new PlatformFinancialOperation())
            ->setPlatformCashSession($session)
            ->setOperationType($operationType)
            ->setType(FlowType::In)
            ->setReferenceType(PlatformReferenceType::Invoice)
            ->setReferenceId((int) ($invoice?->getId() ?? 0))
            ->setAmount(number_format($amount, 2, '.', ''))
            ->setCurrency($currency)
            ->setCreatedBy($managedActor)
            ->setDescription(trim($description));

        $this->em->persist($op);
        $this->em->flush();

        return $op;
    }

    /**
     * Enregistre une dépense centrale (PlatformExpense) et débite le coffre (FlowType::Out).
     */
    public function recordExpense(
        User $actor,
        PlatformBranch $branch,
        string $name,
        float $amount,
        string $description
    ): PlatformExpense {
        $amount = round($amount, 2);
        if ($amount <= 0.0) {
            throw new \DomainException('Le montant de la dépense doit être strictement supérieur à 0.');
        }

        $managedActor = null !== $actor->getId()
            ? ($this->em->find(User::class, (int) $actor->getId()) ?? $actor)
            : $actor;

        $session = $this->getOrCreateDefaultOpenSession($managedActor);
        $currency = $session->getPlatformCashRegister()?->getCurrency();

        if (!$currency instanceof Currency) {
            throw new \DomainException('Aucune devise active sur la caisse centrale.');
        }

        return $this->em->wrapInTransaction(function () use (
            $managedActor,
            $branch,
            $session,
            $currency,
            $name,
            $amount,
            $description
        ): PlatformExpense {
            $expense = (new PlatformExpense())
                ->setName(trim($name))
                ->setAmount(number_format($amount, 2, '.', ''))
                ->setCurrency($currency)
                ->setPlatformBranch($branch)
                ->setDescription(trim($description))
                ->setStatus(ExpenseStatus::Paid)
                ->setCreatedBy($managedActor)
                ->setConfirmedBy($managedActor)
                ->setPlatformCashSession($session);

            $this->em->persist($expense);
            $this->em->flush();

            $op = (new PlatformFinancialOperation())
                ->setPlatformCashSession($session)
                ->setOperationType(PlatformOperationType::Expense)
                ->setType(FlowType::Out)
                ->setReferenceType(PlatformReferenceType::PlatformExpense)
                ->setReferenceId((int) $expense->getId())
                ->setAmount(number_format($amount, 2, '.', ''))
                ->setCurrency($currency)
                ->setCreatedBy($managedActor)
                ->setDescription(sprintf('%s — %s', trim($name), trim($description)));

            $this->em->persist($op);

            return $expense;
        });
    }

    /**
     * Journalise automatiquement un flux externe (abonnement encaissé, commission payée, remboursement).
     */
    public function logLedgerOperation(
        User $actor,
        FlowType $flow,
        PlatformOperationType $operationType,
        PlatformReferenceType $referenceType,
        int $referenceId,
        float $amount,
        Currency $currency,
        string $description
    ): void {
        if ($amount <= 0.0) {
            return;
        }

        $session = $this->getOrCreateDefaultOpenSession($actor);

        $op = (new PlatformFinancialOperation())
            ->setPlatformCashSession($session)
            ->setOperationType($operationType)
            ->setType($flow)
            ->setReferenceType($referenceType)
            ->setReferenceId($referenceId)
            ->setAmount(number_format(round($amount, 2), 2, '.', ''))
            ->setCurrency($currency)
            ->setCreatedBy($actor)
            ->setDescription(trim($description));

        $this->em->persist($op);
    }


    /**
     * Clôture automatiquement la session ouverte de l'admin avec calcul exact du solde théorique,
     * puis ouvre une nouvelle session avec report de solde.
     */
    public function closeAndRotateSession(PlatformCashSession $session, User $actor): PlatformCashSession
    {
        if (CashSessionStatus::Closed === $session->getStatus()) {
            throw new \DomainException('Cette session de caisse est déjà clôturée.');
        }

        $managedActor = null !== $actor->getId()
            ? ($this->em->find(User::class, (int) $actor->getId()) ?? $actor)
            : $actor;

        $inSum = (float) ($this->em->createQueryBuilder()
            ->select('COALESCE(SUM(op.amount), 0)')
            ->from(PlatformFinancialOperation::class, 'op')
            ->andWhere('op.platformCashSession = :sess')
            ->andWhere('op.type = :in')
            ->setParameter('sess', $session)
            ->setParameter('in', FlowType::In)
            ->getQuery()
            ->getSingleScalarResult() ?? 0);

        $outSum = (float) ($this->em->createQueryBuilder()
            ->select('COALESCE(SUM(op.amount), 0)')
            ->from(PlatformFinancialOperation::class, 'op')
            ->andWhere('op.platformCashSession = :sess')
            ->andWhere('op.type = :out')
            ->setParameter('sess', $session)
            ->setParameter('out', FlowType::Out)
            ->getQuery()
            ->getSingleScalarResult() ?? 0);

        $opening = (float) $session->getOpeningBalanceDeclared();
        $closingExpected = round($opening + $inSum - $outSum, 2);
        $now = new \DateTimeImmutable();

        $session
            ->setStatus(CashSessionStatus::Closed)
            ->setClosedBy($managedActor)
            ->setClosedAt($now)
            ->setClosingBalanceExpected(number_format($closingExpected, 2, '.', ''))
            ->setClosingBalanceDeclared(number_format($closingExpected, 2, '.', ''))
            ->setClosingBalanceDifference('0.00')
            ->setManagerConclusion('Clôture administrative automatique avec report de solde.');

        $nextSession = (new PlatformCashSession())
            ->setPlatformCashRegister($session->getPlatformCashRegister())
            ->setPlatformBranch($session->getPlatformBranch())
            ->setOpenedBy($managedActor)
            ->setStatus(CashSessionStatus::Opened)
            ->setOpeningBalanceExpected(number_format($closingExpected, 2, '.', ''))
            ->setOpeningBalanceDeclared(number_format($closingExpected, 2, '.', ''))
            ->setOpenBalanceDifference('0.00')
            ->setOpeningNote('Report automatique de clôture.');

        $this->em->persist($nextSession);
        $this->em->flush();

        return $nextSession;
    }
}
