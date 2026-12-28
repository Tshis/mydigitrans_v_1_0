<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\admin\agency\CashierPaymentData;
use App\Dto\admin\agency\CashRegisterCreateData;
use App\Dto\admin\agency\CashSessionCloseData;
use App\Dto\admin\agency\CashSessionInitData;
use App\Dto\admin\agency\CashSessionOpenData;
use App\Dto\admin\agency\CashSessionValidateData;
use App\Entity\Agency;
use App\Entity\AgencyPayment;
use App\Entity\Branch;
use App\Entity\CashRegister;
use App\Entity\CashSession;
use App\Entity\CashSessionBalance;
use App\Entity\Currency;
use App\Entity\CurrencyAgency;
use App\Entity\ExchangeRate;
use App\Entity\Expense;
use App\Entity\FinancialOperation;
use App\Entity\Reservation;
use App\Entity\Shipment;
use App\Entity\Ticket;
use App\Entity\TripSeat;
use App\Entity\User;
use App\Enum\ActiveStatus;
use App\Enum\AuditAction;
use App\Enum\CashSessionStatus;
use App\Enum\ExpenseStatus;
use App\Enum\FinancialReferenceType;
use App\Enum\FlowType;
use App\Enum\PaymentStatus;
use App\Enum\PaymentType;
use App\Enum\ReservationStatus;
use App\Enum\ShipmentStatus;
use App\Enum\TicketStatus;
use App\Enum\TripSeatStatus;
use Doctrine\ORM\EntityManagerInterface;

final class AgencyCashierService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AuditLogger $auditLogger,
        private readonly ReferenceGenerator $referenceGenerator,
    ) {}



    /**
     * Immatricule un nouveau guichet de caisse (CashRegister).
     *
     * @throws \DomainException
     */
    public function createRegister(CashRegisterCreateData $data, User $actor): CashRegister
    {
        $agency = $actor->getAgency() ?? throw new \DomainException('Agence introuvable.');
        $branch = $data->branch;
        if (null === $branch || $branch->getAgency()?->getId() !== $agency->getId()) {
            throw new \DomainException('Succursale invalide.');
        }

        $rawCode = strtoupper(trim((string) ($data->code ?? '')));
        $code = '' !== $rawCode ? $rawCode : $this->generateRegisterCode($agency, $branch);

        $existing = $this->em->getRepository(CashRegister::class)->findOneBy([
            'agency' => $agency,
            'code'   => $code,
        ]);
        if (null !== $existing) {
            throw new \DomainException(sprintf('Le code guichet [%s] existe déjà dans votre agence.', $code));
        }

        $register = (new CashRegister())
            ->setAgency($agency)
            ->setBranch($branch)
            ->setName(trim((string) $data->name))
            ->setCode($code)
            ->setStatus(ActiveStatus::Active)
            ->setHardware(null !== $data->hardwareNote && '' !== trim($data->hardwareNote) ? ['note' => trim($data->hardwareNote)] : null)
            ->setCreatedBy($actor);

        $this->em->persist($register);

        $this->auditLogger->log(
            action: AuditAction::Create,
            entityName: 'CashRegister',
            entityId: $register->getId(),
            oldValues: null,
            newValues: ['name' => $register->getName(), 'code' => $code, 'branch' => $branch->getName()],
            actor: $actor,
            flush: false
        );

        $this->em->flush();

        return $register;
    }

    /**
     * Trouve la session active (Pending ou Opened) d'un caissier.
     */
    public function findCurrentSessionForCashier(User $cashier): ?CashSession
    {
        return $this->em->createQueryBuilder()
            ->select('cs', 'cr', 'br', 'bal', 'cur')
            ->from(CashSession::class, 'cs')
            ->join('cs.cashRegister', 'cr')
            ->join('cr.branch', 'br')
            ->leftJoin('cs.balances', 'bal')
            ->leftJoin('bal.currency', 'cur')
            ->andWhere('cs.openedBy = :cashier')
            ->andWhere('cs.status IN (:statuses)')
            ->setParameter('cashier', $cashier)
            ->setParameter('statuses', [CashSessionStatus::Pending->value, CashSessionStatus::Opened->value])
            ->orderBy('cs.openedAt', 'DESC')
            ->addOrderBy('cs.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }


    /**
     * Retourne la session ouverte utilisable pour une vente directe :
     * - Pour un agent de guichet : uniquement sa propre session ouverte.
     * - Pour un administrateur du siège : sa session ouverte ou, à défaut, une session ouverte de l'agence (priorité au siège).
     */
    public function findDirectPurchaseSession(User $actor): ?CashSession
    {
        $own = $this->findCurrentSessionForCashier($actor);
        if ($own instanceof CashSession && CashSessionStatus::Opened === $own->getStatus()) {
            return $own;
        }

        $branch = $actor->getBranch();
        $isCentral = null === $branch || AgencyRegistrationService::HEADQUARTERS_CODE === $branch->getCode();
        $agency = $actor->getAgency();

        if (!$isCentral || null === $agency) {
            return null;
        }

        return $this->em->createQueryBuilder()
            ->select('cs', 'cr', 'br')
            ->from(CashSession::class, 'cs')
            ->join('cs.cashRegister', 'cr')
            ->join('cr.branch', 'br')
            ->andWhere('cr.agency = :agency')
            ->andWhere('cs.status = :opened')
            ->setParameter('agency', $agency)
            ->setParameter('opened', CashSessionStatus::Opened->value)
            ->orderBy('CASE WHEN br.code = :hq THEN 0 ELSE 1 END', 'ASC')
            ->addOrderBy('cs.openedAt', 'DESC')
            ->setParameter('hq', AgencyRegistrationService::HEADQUARTERS_CODE)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }


    /**
     * Prépare une session de caisse Top-Down (statut Pending) ou ouvre directement la session si l'utilisateur connecté s'auto-attribue le guichet.
     *
     * @throws \DomainException
     */
    public function initSession(CashSessionInitData $data, User $manager): CashSession
    {
        $agency = $manager->getAgency() ?? throw new \DomainException('Agence introuvable.');
        $register = $data->cashRegister;
        $cashier = $data->cashier ?? $manager;

        if (null === $register || $register->getAgency()?->getId() !== $agency->getId()) {
            throw new \DomainException('Guichet de caisse invalide.');
        }
        if ($cashier->getAgency()?->getId() !== $agency->getId()) {
            throw new \DomainException('Caissier assigné invalide.');
        }

        // Vérifier qu'aucune session n'est déjà ouverte/en attente sur ce guichet
        $busyRegister = $this->em->createQueryBuilder()
            ->select('COUNT(cs.id)')
            ->from(CashSession::class, 'cs')
            ->andWhere('cs.cashRegister = :reg')
            ->andWhere('cs.status IN (:st)')
            ->setParameter('reg', $register)
            ->setParameter('st', [
                CashSessionStatus::Pending->value,
                CashSessionStatus::Opened->value,
                CashSessionStatus::ClosingPending->value,
            ])
            ->getQuery()
            ->getSingleScalarResult();

        if ((int) $busyRegister > 0) {
            throw new \DomainException(sprintf('Le guichet [%s] possède déjà une session ouverte ou en attente.', $register->getCode()));
        }

        // Vérifier que le caissier n'a pas déjà une session active ailleurs
        $existingCashierSession = $this->findCurrentSessionForCashier($cashier);
        if (null !== $existingCashierSession) {
            throw new \DomainException(sprintf('%s possède déjà une session active (%s).', $cashier->getFullName(), $existingCashierSession->getCashRegister()?->getName()));
        }

        $isSelfOpening = $cashier->getId() === $manager->getId();

        $session = (new CashSession())
            ->setCode($this->referenceGenerator->next(CashSession::class, 'code', 'SESS'))
            ->setCashRegister($register)
            ->setOpenedBy($cashier)
            ->setStatus($isSelfOpening ? CashSessionStatus::Opened : CashSessionStatus::Pending);


        $this->em->persist($session);

        $activeCurrencies = $this->getAgencyActiveCurrencies($agency);
        if ([] === $activeCurrencies) {
            throw new \DomainException('Aucune devise active configurée pour cette compagnie.');
        }

        foreach ($activeCurrencies as $currency) {
            $code = (string) $currency->getCode();
            $expected = max(0.0, (float) ($data->amounts[$code] ?? 0));
            $formatted = number_format($expected, 2, '.', '');

            $balance = (new CashSessionBalance())
                ->setCashSession($session)
                ->setCurrency($currency)
                ->setOpeningBalanceExpected($formatted)
                ->setOpeningBalanceDeclared($isSelfOpening ? $formatted : '0.00')
                ->setOpenBalanceDifference($isSelfOpening ? '0.00' : number_format(-$expected, 2, '.', ''))
                ->setOpeningNote($data->openingNote);

            $session->addBalance($balance);
            $this->em->persist($balance);
        }

        $this->auditLogger->log(
            action: AuditAction::Create,
            entityName: 'CashSession',
            entityId: $session->getId(),
            oldValues: null,
            newValues: [
                'register'    => $register->getCode(),
                'cashier'     => $cashier->getFullName(),
                'selfOpening' => $isSelfOpening,
                'status'      => $session->getStatus()->value,
            ],
            actor: $manager,
            flush: false
        );

        $this->em->flush();

        return $session;
    }


    /**
     * Ouverture physique de la session par le caissier après comptage des espèces.
     *
     * @throws \DomainException
     */
    public function openSession(CashSession $session, CashSessionOpenData $data, User $cashier): void
    {
        if (CashSessionStatus::Pending !== $session->getStatus()) {
            throw new \DomainException('Cette session n\'est pas en attente d\'ouverture.');
        }

        $balances = $this->em->getRepository(CashSessionBalance::class)->findBy([
            'cashSession' => $session,
        ]);

        if ([] === $balances) {
            throw new \DomainException('Aucune ligne de dotation trouvée pour cette session.');
        }

        foreach ($balances as $balance) {
            $code = (string) $balance->getCurrency()?->getCode();
            $expected = (float) $balance->getOpeningBalanceExpected();
            $declared = max(0.0, (float) ($data->openingBalances[$code] ?? 0));
            $diff = round($declared - $expected, 2);

            if (abs($diff) > 0.009) {
                throw new \DomainException(sprintf(
                    'Litige de dotation initiale en %s : attendu %s %s, compté %s %s. Contactez le gérant.',
                    $code,
                    number_format($expected, 2, ',', ' '),
                    $code,
                    number_format($declared, 2, ',', ' '),
                    $code
                ));
            }

            $balance->setOpeningBalanceDeclared(number_format($declared, 2, '.', ''))
                ->setOpenBalanceDifference('0.00')
                ->setOpeningObservation($data->openingObservation);
        }

        $session->setStatus(CashSessionStatus::Opened);

        $this->auditLogger->log(
            action: AuditAction::Update,
            entityName: 'CashSession',
            entityId: $session->getId(),
            oldValues: ['status' => CashSessionStatus::Pending->value],
            newValues: ['status' => CashSessionStatus::Opened->value],
            actor: $cashier,
            flush: false
        );

        $this->em->flush();
    }


    /**
     * Calcule le solde global théorique de la session consolidé en devise de base (dotation + IN - OUT),
     * ainsi que les soldes détaillés par devise pour la validation physique.
     *
     * @return array{
     *   baseCode: string,
     *   consolidatedExpected: float,
     *   consolidatedFormatted: string,
     *   consolidatedOut: float,
     *   consolidatedOutFormatted: string,
     *   byCurrency: array<string, array{code: string, name: string, expected: float, formatted: string, opening: float, rateToBase: float}>
     * }
     */
    public function computeSessionTheoreticalBalances(CashSession $session): array
    {
        $this->ensureSessionBalances($session);

        $agency = $session->getCashRegister()?->getAgency();
        $baseCurrency = null !== $agency ? $this->getBaseCurrency($agency) : null;
        $baseCode = (string) ($baseCurrency?->getCode() ?? 'CDF');

        $rows = $this->em->createQueryBuilder()
            ->select('IDENTITY(fo.currency) AS curId', 'fo.type AS flowType', 'COALESCE(SUM(fo.amount), 0) AS total')
            ->from(FinancialOperation::class, 'fo')
            ->andWhere('fo.cashSession = :session')
            ->setParameter('session', $session)
            ->groupBy('curId', 'flowType')
            ->getQuery()
            ->getArrayResult();

        $netMovements = [];
        $outMovements = [];
        foreach ($rows as $row) {
            $cid = (int) $row['curId'];
            $ft = $row['flowType'] instanceof \BackedEnum ? $row['flowType']->value : (string) $row['flowType'];
            $netMovements[$cid] ??= 0.0;
            $outMovements[$cid] ??= 0.0;
            if (FlowType::In->value === $ft) {
                $netMovements[$cid] += (float) $row['total'];
            } else {
                $netMovements[$cid] -= (float) $row['total'];
                $outMovements[$cid] += (float) $row['total'];
            }
        }

        $balances = $this->em->getRepository(CashSessionBalance::class)->findBy([
            'cashSession' => $session,
        ]);

        $orderedCurrencies = null !== $agency ? $this->getAgencyActiveCurrencies($agency) : [];
        $orderMap = [];
        foreach ($orderedCurrencies as $idx => $c) {
            $orderMap[(int) $c->getId()] = $idx;
        }
        usort($balances, static fn(CashSessionBalance $a, CashSessionBalance $b): int => ($orderMap[(int) $a->getCurrency()?->getId()] ?? 99) <=> ($orderMap[(int) $b->getCurrency()?->getId()] ?? 99));

        $byCurrency = [];
        $consolidatedExpected = 0.0;
        $consolidatedOut = 0.0;

        foreach ($balances as $bal) {
            $cur = $bal->getCurrency();
            if (null === $cur) {
                continue;
            }
            $code = (string) $cur->getCode();
            $opening = (float) $bal->getOpeningBalanceDeclared();
            if ($opening <= 0 && CashSessionStatus::Pending === $session->getStatus()) {
                $opening = (float) $bal->getOpeningBalanceExpected();
            }

            $cid = (int) $cur->getId();
            $expected = round($opening + ($netMovements[$cid] ?? 0.0), 2);
            $rate = null !== $agency ? $this->getCurrencyRateToBase($agency, $cur) : 1.0;
            if ($rate <= 0) {
                $rate = 1.0;
            }

            $consolidatedExpected += $expected * $rate;
            $consolidatedOut += ($outMovements[$cid] ?? 0.0) * $rate;

            $byCurrency[$code] = [
                'code'       => $code,
                'name'       => (string) $cur->getName(),
                'opening'    => $opening,
                'expected'   => $expected,
                'formatted'  => number_format($expected, 2, ',', ' '),
                'rateToBase' => $rate,
            ];
        }

        $consolidatedExpected = round($consolidatedExpected, 2);
        $consolidatedOut = round($consolidatedOut, 2);

        return [
            'baseCode'                 => $baseCode,
            'consolidatedExpected'     => $consolidatedExpected,
            'consolidatedFormatted'    => number_format($consolidatedExpected, 2, ',', ' '),
            'consolidatedOut'          => $consolidatedOut,
            'consolidatedOutFormatted' => number_format($consolidatedOut, 2, ',', ' '),
            'byCurrency'               => $byCurrency,
        ];
    }



    /**
     * Clôture la session par le caissier dans la devise de base de l'agence.
     *
     * @throws \DomainException
     */
    public function closeSession(CashSession $session, CashSessionCloseData $data, User $cashier): void
    {
        if (CashSessionStatus::Opened !== $session->getStatus()) {
            throw new \DomainException('Seule une session ouverte peut être clôturée.');
        }

        $theoretical = $this->computeSessionTheoreticalBalances($session);
        $baseCode = $theoretical['baseCode'];
        $expectedBase = $theoretical['consolidatedExpected'];
        $declaredBase = max(0.0, (float) ($data->physicalBalances[$baseCode] ?? 0));
        $diffBase = round($declaredBase - $expectedBase, 2);

        $balances = $this->em->getRepository(CashSessionBalance::class)->findBy([
            'cashSession' => $session,
        ]);

        foreach ($balances as $bal) {
            $code = (string) $bal->getCurrency()?->getCode();
            if ($code === $baseCode) {
                $bal->setClosingBalanceExpected(number_format($expectedBase, 2, '.', ''))
                    ->setClosingBalanceDeclared(number_format($declaredBase, 2, '.', ''))
                    ->setClosingBalanceDifference(number_format($diffBase, 2, '.', ''))
                    ->setClosingObservation($data->closingObservation);
            } else {
                $bal->setClosingBalanceExpected('0.00')
                    ->setClosingBalanceDeclared('0.00')
                    ->setClosingBalanceDifference('0.00')
                    ->setClosingObservation($data->closingObservation);
            }
        }

        $session->setStatus(CashSessionStatus::ClosingPending)
            ->setClosedAt(new \DateTimeImmutable());

        $this->auditLogger->log(
            action: AuditAction::Update,
            entityName: 'CashSession',
            entityId: $session->getId(),
            oldValues: ['status' => CashSessionStatus::Opened->value],
            newValues: [
                'status'       => CashSessionStatus::ClosingPending->value,
                'baseCurrency' => $baseCode,
                'expected'     => $expectedBase,
                'declared'     => $declaredBase,
                'diff'         => $diffBase,
            ],
            actor: $cashier,
            flush: false
        );

        $this->em->flush();
    }


    /**
     * Arbitrage final du gérant / admin : permet de rectifier le montant physique recompté
     * si le caissier a commis une erreur de saisie lors de sa déclaration, recalcule l'écart
     * et passe la session au statut définitif Closed.
     *
     * @param array<string, mixed> $rectifiedBalances Ex: ['CDF' => '120000']
     * @throws \DomainException
     */
    public function validateClosedSession(CashSession $session, CashSessionValidateData $data, User $validator, array $rectifiedBalances = []): void
    {
        if (CashSessionStatus::ClosingPending !== $session->getStatus()) {
            throw new \DomainException('Cette session n\'est pas en attente d\'arbitrage.');
        }

        if ($session->getOpenedBy()?->getId() === $validator->getId()) {
            throw new \DomainException('Vous ne pouvez pas arbitrer votre propre session de caisse.');
        }

        $auditChanges = [];

        foreach ($session->getBalances() as $bal) {
            $code = (string) $bal->getCurrency()?->getCode();
            if ('' === $code || !isset($rectifiedBalances[$code]) || '' === trim((string) $rectifiedBalances[$code])) {
                continue;
            }

            $newDeclared = round(max(0.0, (float) $rectifiedBalances[$code]), 2);
            $oldDeclared = round((float) ($bal->getClosingBalanceDeclared() ?? 0.0), 2);

            if (abs($newDeclared - $oldDeclared) >= 0.01) {
                $expected = round((float) ($bal->getClosingBalanceExpected() ?? 0.0), 2);
                $newDiff = round($newDeclared - $expected, 2);

                $bal->setClosingBalanceDeclared(number_format($newDeclared, 2, '.', ''))
                    ->setClosingBalanceDifference(number_format($newDiff, 2, '.', ''));

                $auditChanges[$code] = [
                    'declaredByCashier' => $oldDeclared,
                    'rectifiedByManager' => $newDeclared,
                    'newDifference'     => $newDiff,
                ];
            }
        }

        $conclusion = trim((string) $data->managerConclusion);
        foreach ($session->getBalances() as $bal) {
            $existingObs = $bal->getClosingObservation();
            $bal->setClosingObservation(
                null !== $existingObs && '' !== $existingObs
                    ? $existingObs . "\n[Arbitrage Gérant] " . $conclusion
                    : '[Arbitrage Gérant] ' . $conclusion
            );
        }

        $session->setStatus(CashSessionStatus::Closed)
            ->setClosedBy($validator)
            ->setClosedAt(new \DateTimeImmutable());

        $this->auditLogger->log(
            action: AuditAction::Update,
            entityName: 'CashSession',
            entityId: $session->getId(),
            oldValues: ['status' => CashSessionStatus::ClosingPending->value],
            newValues: [
                'status'        => CashSessionStatus::Closed->value,
                'validator'     => $validator->getFullName(),
                'conclusion'    => $conclusion,
                'rectifications' => $auditChanges,
            ],
            actor: $validator,
            flush: false
        );

        $this->em->flush();
    }



    /**
     * @return list<Currency>
     */
    public function getAgencyActiveCurrencies(Agency $agency): array
    {
        /** @var list<CurrencyAgency> $rows */
        $rows = $this->em->createQueryBuilder()
            ->select('ca', 'c')
            ->from(CurrencyAgency::class, 'ca')
            ->join('ca.currency', 'c')
            ->andWhere('ca.agency = :agency')
            ->andWhere('ca.isActive = :yes')
            ->setParameter('agency', $agency)
            ->setParameter('yes', true)
            ->orderBy('ca.isBase', 'DESC')
            ->addOrderBy('c.code', 'ASC')
            ->getQuery()
            ->getResult();

        return array_values(array_filter(array_map(
            static fn(CurrencyAgency $ca): ?Currency => $ca->getCurrency(),
            $rows
        )));
    }

    /**
     * 
     * Retourne la valeur  devise de base de l'agence .
     */
    private function getBaseCurrency(Agency $agency): ?Currency
    {
        $baseRel = $this->em->getRepository(CurrencyAgency::class)->findOneBy([
            'agency'   => $agency,
            'isBase'   => true,
            'isActive' => true,
        ]);

        return $baseRel?->getCurrency() ?? $agency->getDefaultCurrency();
    }//getBaseCurrency




    /**
     * Retourne la valeur de 1 unité de $currency dans la devise de base de l'agence (ex: 1 USD = 2300 CDF -> 2300.0).
     */
    private function getCurrencyRateToBase(Agency $agency, Currency $currency): float
    {
        $baseRel = $this->em->getRepository(CurrencyAgency::class)->findOneBy([
            'agency'   => $agency,
            'isBase'   => true,
            'isActive' => true,
        ]);

        $baseCurrency = $baseRel?->getCurrency();
        if (null === $baseCurrency || $baseCurrency->getId() === $currency->getId()) {
            return 1.0;
        }

        $row = $this->em->createQueryBuilder()
            ->select('er.rate')
            ->from(ExchangeRate::class, 'er')
            ->andWhere('er.agency = :agency')
            ->andWhere('er.baseCurrency = :base')
            ->andWhere('er.targetCurrency = :target')
            ->andWhere('er.effectiveFrom <= :now')
            ->setParameter('agency', $agency)
            ->setParameter('base', $baseCurrency)
            ->setParameter('target', $currency)
            ->setParameter('now', new \DateTimeImmutable())
            ->orderBy('er.effectiveFrom', 'DESC')
            ->addOrderBy('er.createdAt', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return null !== $row ? (float) $row['rate'] : 0.0;
    }





    /**
     * Recherche un bon client (Réservation billet ou Colis fret) par sa référence pour le guichet d'encaissement.
     *
     * @return array<string, mixed>|null
     */
    public function lookupVoucher(Agency $agency, string $rawReference): ?array
    {
        $ref = strtoupper(trim($rawReference));
        if ('' === $ref) {
            return null;
        }

        // 1. Recherche dans Reservation
        $reservation = $this->em->createQueryBuilder()
            ->select('r', 't', 'rt', 'b', 'u', 'depSt', 'arrSt', 'cur', 'tk', 'ts', 'st')
            ->from(Reservation::class, 'r')
            ->join('r.trip', 't')
            ->join('t.route', 'rt')
            ->join('t.bus', 'b')
            ->join('r.user', 'u')
            ->join('r.departureStop', 'depSt')
            ->join('r.arrivalStop', 'arrSt')
            ->join('r.currency', 'cur')
            ->leftJoin('r.tickets', 'tk')
            ->leftJoin('tk.tripSeat', 'ts')
            ->leftJoin('ts.seat', 'st')
            ->andWhere('r.agency = :agency')
            ->andWhere('UPPER(r.reference) = :ref')
            ->setParameter('agency', $agency)
            ->setParameter('ref', $ref)
            ->getQuery()
            ->getOneOrNullResult();


        if ($reservation instanceof Reservation) {
            if (ReservationStatus::Cancelled === $reservation->getStatus()) {
                return ['error' => 'Cette réservation a été annulée et ne peut plus être encaissée.'];
            }

            if (
                ReservationStatus::Expired === $reservation->getStatus()
                || (null !== $reservation->getExpiresAt() && $reservation->getExpiresAt() <= new \DateTimeImmutable())
            ) {
                return ['error' => 'Cette réservation a expiré et ses sièges ont été libérés.'];
            }


            $alreadyPaid = $this->getConfirmedPaidTotal($agency, PaymentType::Reservation, (string) $reservation->getReference());
            $totalAmount = (float) $reservation->getTotalAmount();
            $remaining = max(0.0, round($totalAmount - $alreadyPaid, 2));

            if ($remaining <= 0.0) {
                return ['error' => sprintf('La réservation [%s] est déjà intégralement acquittée.', $reservation->getReference())];
            }

            // 1. Dans lookupVoucher() :
            $seats = [];
            foreach ($reservation->getTickets() as $ticket) {
                $seats[] = $ticket->getTripSeat()?->getSeat()?->getSeatLabel() ?? '-';
            }


            return [
                'docType'       => 'reservation',
                'natureLabel'   => 'BON DE RÉSERVATION PASSAGER',
                'reference'     => (string) $reservation->getReference(),
                'amountRaw'     => $remaining,
                'currencyId'    => $reservation->getCurrency()?->getId(),
                'currencyCode'  => (string) $reservation->getCurrency()?->getCode(),
                'actor1Label'   => 'Bénéficiaire / Voyageur',
                'actor1Name'    => (string) $reservation->getUser()?->getFullName(),
                'actor1Phone'   => (string) $reservation->getUser()?->getPhone(),
                'actor2Label'   => 'Logistique Associée',
                'actor2Name'    => sprintf('%s → %s', $reservation->getDepartureStop()?->getCity(), $reservation->getArrivalStop()?->getCity()),
                'actor2Phone'   => sprintf('%s %s | Siège(s) : %s', $reservation->getTrip()?->getBus()?->getBrand(), $reservation->getTrip()?->getBus()?->getModel(), implode(', ', $seats)),
            ];
        }

        // 2. Recherche dans Shipment (Colis / Fret)
        $shipment = $this->em->createQueryBuilder()
            ->select('s', 't', 'rt', 'snd', 'rcv', 'depSt', 'arrSt', 'cur')
            ->from(Shipment::class, 's')
            ->join('s.trip', 't')
            ->join('t.route', 'rt')
            ->join('s.sender', 'snd')
            ->join('s.receiver', 'rcv')
            ->join('s.departureStop', 'depSt')
            ->join('s.arrivalStop', 'arrSt')
            ->join('s.currency', 'cur')
            ->andWhere('s.agency = :agency')
            ->andWhere('UPPER(s.reference) = :ref')
            ->setParameter('agency', $agency)
            ->setParameter('ref', $ref)
            ->getQuery()
            ->getOneOrNullResult();

        if ($shipment instanceof Shipment) {
            if (ShipmentStatus::Cancelled === $shipment->getStatus()) {
                return ['error' => 'Ce bordereau de fret a été annulé.'];
            }

            $alreadyPaid = $this->getConfirmedPaidTotal($agency, PaymentType::Shipment, (string) $shipment->getReference());
            $totalAmount = (float) $shipment->getPrice();
            $remaining = max(0.0, round($totalAmount - $alreadyPaid, 2));

            if ($remaining <= 0.0) {
                return ['error' => sprintf('Le colis [%s] est déjà intégralement acquitté.', $shipment->getReference())];
            }

            return [
                'docType'       => 'shipment',
                'natureLabel'   => 'BORDEREAU DE FRET & COLIS',
                'reference'     => (string) $shipment->getReference(),
                'amountRaw'     => $remaining,
                'currencyId'    => $shipment->getCurrency()?->getId(),
                'currencyCode'  => (string) $shipment->getCurrency()?->getCode(),
                'actor1Label'   => 'Expéditeur & Destinataire',
                'actor1Name'    => sprintf('%s → %s', $shipment->getSender()?->getFullName(), $shipment->getReceiver()?->getFullName()),
                'actor1Phone'   => sprintf('Tél Dest: %s', $shipment->getReceiver()?->getPhone()),
                'actor2Label'   => 'Marchandise & Axe',
                'actor2Name'    => sprintf('%s (%s Kg)', $shipment->getDescription(), $shipment->getWeight()),
                'actor2Phone'   => sprintf('%s → %s', $shipment->getDepartureStop()?->getCity(), $shipment->getArrivalStop()?->getCity()),
            ];
        }

        return null;
    }


    /**
     * Encaisse un bon (Réservation ou Colis) dans la session de caisse active.
     * Gère le rendu de monnaie : si le client remet un montant supérieur (ex: 15 USD = 34 500 CDF pour un bon de 30 000 CDF),
     * la différence (4 500 CDF) est rendue au client et le tiroir est crédité de la recette nette exacte.
     *
     * @throws \DomainException
     */
    public function processPayment(CashierPaymentData $data, CashSession $session, User $cashier): AgencyPayment
    {
        if (CashSessionStatus::Opened !== $session->getStatus()) {
            throw new \DomainException('Votre session de caisse n\'est pas ouverte.');
        }

        $agency = $cashier->getAgency() ?? throw new \DomainException('Agence introuvable.');
        $voucher = $this->lookupVoucher($agency, (string) $data->voucherReference);

        if (null === $voucher) {
            throw new \DomainException('Aucun bon client trouvé avec cette référence.');
        }
        if (isset($voucher['error'])) {
            throw new \DomainException((string) $voucher['error']);
        }

        $capturedCurrency = $data->capturedCurrency ?? throw new \DomainException('Devise d\'encaissement requise.');
        $tenderedAmount = round((float) $data->capturedAmount, 2);
        if ($tenderedAmount <= 0) {
            throw new \DomainException('Le montant remis par le client doit être supérieur à 0.');
        }

        $discount = max(0.0, (float) ($data->discountAmount ?? 0.0));
        if ($discount > 0 && (null === $data->discountObservation || '' === trim($data->discountObservation))) {
            throw new \DomainException('Une observation justificative est obligatoire lorsqu\'une remise est appliquée.');
        }

        $baseAmount = (float) $voucher['amountRaw'];
        $netInVoucherCurrency = 'percent' === $data->discountType
            ? round($baseAmount - ($baseAmount * min(100.0, $discount) / 100.0), 2)
            : max(0.0, round($baseAmount - $discount, 2));

        $voucherCurrency = $this->em->getRepository(Currency::class)->find((int) $voucher['currencyId']);
        if (!$voucherCurrency instanceof Currency) {
            throw new \DomainException('Devise du document introuvable.');
        }

        $baseCurrency = $this->getBaseCurrency($agency) ?? $voucherCurrency;
        $rateVoucherToBase = $this->getCurrencyRateToBase($agency, $voucherCurrency);
        $rateCapturedToBase = $this->getCurrencyRateToBase($agency, $capturedCurrency);

        if ($rateVoucherToBase <= 0 || $rateCapturedToBase <= 0) {
            throw new \DomainException(sprintf(
                'Aucun taux de change actif configuré pour convertir %s vers %s.',
                $voucher['currencyCode'],
                $capturedCurrency->getCode()
            ));
        }

        // Conversion du net dû et du montant remis en devise de base (ex: CDF)
        $dueInBase = round($netInVoucherCurrency * $rateVoucherToBase, 2);
        $tenderedInBase = round($tenderedAmount * $rateCapturedToBase, 2);
        $toleranceBase = max(1.0, round($dueInBase * 0.005, 2));

        if (($tenderedInBase + $toleranceBase) < $dueInBase) {
            $expectedInCaptured = round($dueInBase / $rateCapturedToBase, 2);
            throw new \DomainException(sprintf(
                'Montant remis insuffisant : %s %s attendus (équivalent de %s %s), remis %s %s.',
                number_format($expectedInCaptured, 2, ',', ' '),
                $capturedCurrency->getCode(),
                number_format($dueInBase, 2, ',', ' '),
                $baseCurrency->getCode(),
                number_format($tenderedAmount, 2, ',', ' '),
                $capturedCurrency->getCode()
            ));
        }

        // Monnaie rendue au client en devise de base (si le client a donné un billet supérieur)
        $changeInBase = max(0.0, round($tenderedInBase - $dueInBase, 2));

        // Recette nette comptabilisée dans la devise encaissée (sans le surplus rendu en monnaie)
        $netBookedInCaptured = ($capturedCurrency->getId() === $voucherCurrency->getId())
            ? $netInVoucherCurrency
            : round($dueInBase / $rateCapturedToBase, 2);

        $isReservation = 'reservation' === $voucher['docType'];
        $paymentType = $isReservation ? PaymentType::Reservation : PaymentType::Shipment;
        $ref = (string) $voucher['reference'];

        $payment = (new AgencyPayment())
            ->setCode($this->referenceGenerator->next(AgencyPayment::class, 'code', 'PAY'))
            ->setType($paymentType)
            ->setReference($ref)
            ->setAmount(number_format($netBookedInCaptured, 2, '.', ''))
            ->setCurrency($capturedCurrency)
            ->setPaymentMethod($data->paymentMethod)
            ->setStatus(PaymentStatus::Confirmed)
            ->setCashSession($session)
            ->setCreatedBy($cashier)
            ->setConfirmedBy($cashier)
            ->setConfirmedAt(new \DateTimeImmutable())
            ->setAgency($agency)
            ->setBranch($session->getCashRegister()?->getBranch());

        $this->em->persist($payment);
        $this->em->flush();

        $desc = sprintf(
            'Encaissement %s [%s] (%s)',
            $isReservation ? 'Réservation' : 'Colis Fret',
            $ref,
            $voucher['actor1Name']
        );
        if ($capturedCurrency->getId() !== $baseCurrency->getId()) {
            $desc .= sprintf(' — Équiv. %s %s', number_format($dueInBase, 2, ',', ' '), $baseCurrency->getCode());
        }
        if ($changeInBase > 0.01) {
            $desc .= sprintf(
                ' | Reçu: %s %s — Monnaie rendue: %s %s',
                number_format($tenderedAmount, 2, ',', ' '),
                $capturedCurrency->getCode(),
                number_format($changeInBase, 2, ',', ' '),
                $baseCurrency->getCode()
            );
        }
        if ($discount > 0) {
            $desc .= sprintf(' | Remise: %s (%s) — Motif: %s', $discount, $data->discountType, trim((string) $data->discountObservation));
        }

        $operation = (new FinancialOperation())
            ->setCashSession($session)
            ->setType(FlowType::In)
            ->setReferenceType(FinancialReferenceType::AgencyPayment)
            ->setReferenceId((int) $payment->getId())
            ->setAmount(number_format($netBookedInCaptured, 2, '.', ''))
            ->setCurrency($capturedCurrency)
            ->setCreatedBy($cashier)
            ->setDescription($desc);

        $this->em->persist($operation);

        if ($isReservation) {
            $reservation = $this->em->getRepository(Reservation::class)->findOneBy(['agency' => $agency, 'reference' => $ref]);
            if ($reservation instanceof Reservation) {
                $reservation->setStatus(ReservationStatus::Paid);

                /** @var list<TripSeat> $tripSeats */
                $tripSeats = $this->em->getRepository(TripSeat::class)->findBy(['reservation' => $reservation]);
                $seatCount = max(1, \count($tripSeats));
                $unitPrice = round((float) $reservation->getTotalAmount() / $seatCount, 2);

                $existingByTripSeatId = [];
                foreach ($reservation->getTickets() as $existingTicket) {
                    $existingTicket->setStatus(TicketStatus::Paid);
                    $tsId = $existingTicket->getTripSeat()?->getId();
                    if (null !== $tsId) {
                        $existingByTripSeatId[(int) $tsId] = true;
                    }
                }

                $travelerName = (string) ($reservation->getUser()?->getFullName() ?? 'Passager');
                $travelerPhone = (string) ($reservation->getUser()?->getPhone() ?? '-');
                $ticketCurrency = $reservation->getCurrency() ?? $capturedCurrency;

                foreach ($tripSeats as $ts) {
                    $ts->setSeatStatus(\App\Enum\TripSeatStatus::Reserved)
                        ->setHeldUntil(null);

                    $tsId = (int) $ts->getId();
                    if (isset($existingByTripSeatId[$tsId])) {
                        continue;
                    }

                    $ticket = (new Ticket())
                        ->setAgency($agency)
                        ->setTicketNumber($this->generateUniqueTicketNumber())
                        ->setReservation($reservation)
                        ->setTripSeat($ts)
                        ->setTravelerName($travelerName)
                        ->setTravelerPhone($travelerPhone)
                        ->setPrice(number_format($unitPrice, 2, '.', ''))
                        ->setCurrency($ticketCurrency)
                        ->setStatus(TicketStatus::Paid);

                    $this->em->persist($ticket);
                }
            }
        } else {
            $shipment = $this->em->getRepository(Shipment::class)->findOneBy(['agency' => $agency, 'reference' => $ref]);
            if ($shipment instanceof Shipment && ShipmentStatus::Pending === $shipment->getStatus()) {
                $shipment->setStatus(ShipmentStatus::InTransit);
            }
        }


        $this->auditLogger->log(
            action: AuditAction::Create,
            entityName: 'AgencyPayment',
            entityId: $payment->getId(),
            oldValues: null,
            newValues: [
                'type'         => $paymentType->value,
                'ref'          => $ref,
                'amount'       => $payment->getAmount(),
                'currency'     => $capturedCurrency->getCode(),
                'dueInBase'    => $dueInBase,
                'changeInBase' => $changeInBase,
                'session'      => $session->getId(),
            ],
            actor: $cashier,
            flush: false
        );
        $this->em->flush();

        return $payment;
    }



    /**
     * Vente directe au guichet (sans réservation préalable) :
     * Vérifie que le caissier a une session ouverte, encaisse immédiatement dans sa caisse,
     * marque les sièges comme Reserved, crée une Reservation Paid et génère les Ticket officiels.
     *
     * @param list<string> $seatLabels
     * @return array{payment: \App\Entity\AgencyPayment, tickets: list<Ticket>}
     *
     * @throws \DomainException
     */
    public function processDirectTripPurchase(
        \App\Entity\Trip $trip,
        int $departureStopId,
        int $arrivalStopId,
        array $seatLabels,
        string $passengerName,
        string $passengerPhone,
        int $capturedCurrencyId,
        float $amountTendered,
        User $cashier
    ): array {
        $agency = $cashier->getAgency() ?? throw new \DomainException('Agence introuvable.');
        $session = $this->findDirectPurchaseSession($cashier);


        if (!$session instanceof CashSession || CashSessionStatus::Opened !== $session->getStatus()) {
            throw new \DomainException('Vous devez disposer d\'une session de caisse ouverte pour effectuer une vente directe.');
        }

        if (!\in_array($trip->getStatus(), [\App\Enum\TripStatus::Scheduled, \App\Enum\TripStatus::Boarding], true)) {
            throw new \DomainException('Ce voyage n\'est plus ouvert à la vente directe.');
        }

        $depStop = $this->em->getRepository(\App\Entity\RouteStop::class)->find($departureStopId);
        $arrStop = $this->em->getRepository(\App\Entity\RouteStop::class)->find($arrivalStopId);
        $route = $trip->getRoute();

        if (
            !$depStop instanceof \App\Entity\RouteStop
            || !$arrStop instanceof \App\Entity\RouteStop
            || $depStop->getRoute()?->getId() !== $route?->getId()
            || $arrStop->getRoute()?->getId() !== $route?->getId()
        ) {
            throw new \DomainException('Les arrêts sélectionnés ne correspondent pas à l\'itinéraire de ce voyage.');
        }

        if ($depStop->getId() === $arrStop->getId() || $depStop->getStopOrder() >= $arrStop->getStopOrder()) {
            throw new \DomainException('L\'arrêt d\'arrivée doit être situé après l\'arrêt de départ sur l\'itinéraire.');
        }

        $labels = array_values(array_unique(array_filter(array_map('trim', $seatLabels))));
        if ([] === $labels) {
            throw new \DomainException('Veuillez sélectionner au moins un siège sur le plan du bus.');
        }

        $capturedCurrency = $this->em->getRepository(\App\Entity\Currency::class)->find($capturedCurrencyId);
        if (!$capturedCurrency instanceof \App\Entity\Currency) {
            throw new \DomainException('Devise d\'encaissement invalide.');
        }

        // Recherche des tarifs actifs sur ce tronçon (Standard et VIP éventuel) via App\Entity\Fare
        $now = new \DateTimeImmutable();
        /** @var list<\App\Entity\Fare> $fares */
        $fares = $this->em->createQueryBuilder()
            ->select('f', 'cur')
            ->from(\App\Entity\Fare::class, 'f')
            ->join('f.currency', 'cur')
            ->andWhere('f.targetType = :targetType')
            ->andWhere('f.targetId = :targetId')
            ->andWhere('f.departureStop = :depStop')
            ->andWhere('f.arrivalStop = :arrStop')
            ->andWhere('f.isActive = :active')
            ->andWhere('f.validFrom <= :now')
            ->andWhere('f.validUntil IS NULL OR f.validUntil >= :now')
            ->setParameter('targetType', \App\Enum\FareTargetType::Route)
            ->setParameter('targetId', (int) $route?->getId())
            ->setParameter('depStop', $depStop)
            ->setParameter('arrStop', $arrStop)
            ->setParameter('active', true)
            ->setParameter('now', $now)
            ->orderBy('f.validFrom', 'DESC')
            ->getQuery()
            ->getResult();

        $standardFare = null;
        $vipFare = null;
        foreach ($fares as $f) {
            if (\App\Enum\FareType::Standard === $f->getFareType() && null === $standardFare) {
                $standardFare = $f;
            }
            if (\App\Enum\FareType::Vip === $f->getFareType() && null === $vipFare) {
                $vipFare = $f;
            }
        }

        if (null === $standardFare && null === $vipFare) {
            throw new \DomainException('Aucun tarif actif n\'est configuré pour ce tronçon.');
        }

        $baseCurrency = ($standardFare ?? $vipFare)?->getCurrency() ?? $agency->getDefaultCurrency();
        $standardAmount = (float) (($standardFare ?? $vipFare)?->getAmount() ?? 0.0);
        $vipAmount = null !== $vipFare ? (float) $vipFare->getAmount() : $standardAmount;

        /** @var list<array{tripSeat: TripSeat, price: float}> $selectedTripSeats */
        $selectedTripSeats = [];
        $totalExpectedInBase = 0.0;

        foreach ($labels as $label) {
            $ts = $this->em->createQueryBuilder()
                ->select('ts', 's')
                ->from(TripSeat::class, 'ts')
                ->join('ts.seat', 's')
                ->andWhere('ts.trip = :trip')
                ->andWhere('s.seatLabel = :label')
                ->setParameter('trip', $trip)
                ->setParameter('label', $label)
                ->getQuery()
                ->getOneOrNullResult();

            if (!$ts instanceof TripSeat) {
                throw new \DomainException(sprintf('Siège [%s] introuvable sur ce voyage.', $label));
            }
            if (TripSeatStatus::Available !== $ts->getSeatStatus()) {
                throw new \DomainException(sprintf('Le siège [%s] n\'est plus disponible.', $label));
            }

            $seatPrice = \App\Enum\SeatType::Vip === $ts->getSeat()?->getType() ? $vipAmount : $standardAmount;
            $totalExpectedInBase += $seatPrice;
            $selectedTripSeats[] = ['tripSeat' => $ts, 'price' => $seatPrice];
        }

        // Conversion du montant attendu dans la devise perçue au comptoir
        $expectedInCaptured = $totalExpectedInBase;
        if (null !== $baseCurrency && $baseCurrency->getId() !== $capturedCurrency->getId()) {
            $rate = $this->findActiveRate($agency, $baseCurrency, $capturedCurrency, $now);
            $expectedInCaptured = round($totalExpectedInBase * $rate, 2);
        }

        if ($amountTendered + 0.01 < $expectedInCaptured) {
            throw new \DomainException(sprintf(
                'Montant remis insuffisant (%s %s requis pour ce billet).',
                number_format($expectedInCaptured, 2, ',', ' '),
                $capturedCurrency->getCode()
            ));
        }

        $cleanName = trim($passengerName) ?: 'Passager Comptoir';
        $cleanPhone = trim($passengerPhone) ?: '+243000000000';
        $passengerUser = $this->resolveOrCreatePassengerUser($cleanName, $cleanPhone);
        $this->em->flush();

        // Création de la réservation immédiatement soldée (Paid)
        $resRef = sprintf('RSV-%s-%04d', date('ym'), random_int(1000, 9999));
        $reservation = (new Reservation())
            ->setAgency($agency)
            ->setReference($resRef)
            ->setUser($passengerUser)
            ->setTrip($trip)
            ->setDepartureStop($depStop)
            ->setArrivalStop($arrStop)
            ->setCreatedBy($cashier)
            ->setTotalAmount(number_format($totalExpectedInBase, 2, '.', ''))
            ->setCurrency($baseCurrency)
            ->setStatus(ReservationStatus::Paid);
        $this->em->persist($reservation);

        // Enregistrement du paiement en caisse
        $payment = (new \App\Entity\AgencyPayment())
            ->setCode($this->referenceGenerator->next(\App\Entity\AgencyPayment::class, 'code', 'PAY'))
            ->setAgency($agency)
            ->setCashSession($session)
            ->setType(\App\Enum\PaymentType::Reservation)
            ->setReference($resRef)
            ->setAmount(number_format($expectedInCaptured, 2, '.', ''))
            ->setCurrency($capturedCurrency)
            ->setPaymentMethod(\App\Enum\PaymentMethod::Cash)
            ->setStatus(PaymentStatus::Confirmed)
            ->setCreatedBy($cashier)
            ->setConfirmedBy($cashier)
            ->setConfirmedAt($now)
            ->setBranch($session->getCashRegister()?->getBranch());
        $this->em->persist($payment);
        $this->em->flush();

        // Mouvement financier IN dans le tiroir de la session ouverte
        $operation = (new FinancialOperation())
            ->setCashSession($session)
            ->setType(FlowType::In)
            ->setReferenceType(FinancialReferenceType::AgencyPayment)
            ->setReferenceId((int) $payment->getId())
            ->setAmount(number_format($expectedInCaptured, 2, '.', ''))
            ->setCurrency($capturedCurrency)
            ->setCreatedBy($cashier)
            ->setDescription(sprintf('Vente directe guichet [%s] (%s)', $resRef, $cleanName));
        $this->em->persist($operation);

        // Génération immédiate des billets officiels et blocage des sièges
        $createdTickets = [];
        foreach ($selectedTripSeats as $item) {
            /** @var TripSeat $ts */
            $ts = $item['tripSeat'];
            $ts->setSeatStatus(TripSeatStatus::Reserved)
                ->setReservation($reservation)
                ->setHeldUntil(null);

            $ticket = (new Ticket())
                ->setAgency($agency)
                ->setTicketNumber($this->generateUniqueTicketNumber())
                ->setReservation($reservation)
                ->setTripSeat($ts)
                ->setTravelerName($cleanName)
                ->setTravelerPhone($cleanPhone)
                ->setPrice(number_format((float) $item['price'], 2, '.', ''))
                ->setCurrency($baseCurrency)
                ->setStatus(TicketStatus::Paid);

            $this->em->persist($ticket);
            $createdTickets[] = $ticket;
        }

        $this->auditLogger->log(
            action: AuditAction::Create,
            entityName: 'AgencyPayment',
            entityId: $payment->getId(),
            oldValues: null,
            newValues: [
                'mode'     => 'direct_purchase',
                'ref'      => $resRef,
                'amount'   => $payment->getAmount(),
                'currency' => $capturedCurrency->getCode(),
                'seats'    => $labels,
            ],
            actor: $cashier,
            flush: false
        );

        $this->em->flush();

        return [
            'payment' => $payment,
            'tickets' => $createdTickets,
        ];
    }



    private function findActiveRate(Agency $agency, \App\Entity\Currency $from, \App\Entity\Currency $to, \DateTimeImmutable $now): float
    {
        if ($from->getId() === $to->getId()) {
            return 1.0;
        }

        // 1. Taux direct (from -> to)
        $direct = $this->em->createQueryBuilder()
            ->select('er.rate')
            ->from(\App\Entity\ExchangeRate::class, 'er')
            ->andWhere('er.agency = :agency')
            ->andWhere('er.baseCurrency = :from')
            ->andWhere('er.targetCurrency = :to')
            ->andWhere('er.effectiveFrom <= :now')
            ->setParameter('agency', $agency)
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->setParameter('now', $now)
            ->orderBy('er.effectiveFrom', 'DESC')
            ->addOrderBy('er.createdAt', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        if (null !== $direct && (float) $direct['rate'] > 0.0) {
            return (float) $direct['rate'];
        }

        // 2. Taux inverse (to -> from)
        $inverse = $this->em->createQueryBuilder()
            ->select('er.rate')
            ->from(\App\Entity\ExchangeRate::class, 'er')
            ->andWhere('er.agency = :agency')
            ->andWhere('er.baseCurrency = :to')
            ->andWhere('er.targetCurrency = :from')
            ->andWhere('er.effectiveFrom <= :now')
            ->setParameter('agency', $agency)
            ->setParameter('to', $to)
            ->setParameter('from', $from)
            ->setParameter('now', $now)
            ->orderBy('er.effectiveFrom', 'DESC')
            ->addOrderBy('er.createdAt', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        if (null !== $inverse && (float) $inverse['rate'] > 0.0) {
            return 1.0 / (float) $inverse['rate'];
        }

        throw new \DomainException(sprintf(
            'Aucun taux de change actif trouvé entre %s et %s.',
            $from->getCode(),
            $to->getCode()
        ));
    } //findActiveRate


    private function resolveOrCreatePassengerUser(string $fullName, string $phone): User
    {
        $normalizedPhone = substr((string) preg_replace('/[^\d+]/', '', $phone), 0, 30);
        if ('' !== $normalizedPhone) {
            $existing = $this->em->getRepository(User::class)->findOneBy(['phone' => $normalizedPhone]);
            if ($existing instanceof User) {
                return $existing;
            }
        }

        $parts = preg_split('/\s+/', trim($fullName), 2) ?: ['Passager', 'Comptoir'];
        $firstname = $parts[0] ?: 'Passager';
        $lastname = $parts[1] ?? 'Voyageur';

        $code = 'USR-' . strtoupper(bin2hex(random_bytes(4)));
        $dummyEmail = sprintf('passager.%s@guest.mydigitrans.local', strtolower(bin2hex(random_bytes(5))));

        $guest = (new User())
            ->setFirstname($firstname)
            ->setLastname($lastname)
            ->setPhone('' !== $normalizedPhone ? $normalizedPhone : '+243000000000')
            ->setEmail($dummyEmail)
            ->setUserType(\App\Enum\UserType::Client)
            ->setCode($code)
            ->setIsActive(true)
            ->setPassword('$2y$13$guest.account.not.for.login.hash.placeholder');

        $this->em->persist($guest);

        return $guest;
    } //resolveOrCreatePassengerUser





    private function generateUniqueTicketNumber(): string
    {
        $repo = $this->em->getRepository(Ticket::class);
        do {
            $candidate = sprintf('TK-%s-%05d', date('ym'), random_int(10000, 99999));
        } while (null !== $repo->findOneBy(['ticketNumber' => $candidate]));

        return $candidate;
    }//generateUniqueTicketNumber




    /**
     * Exécute physiquement un bon de décaissement approuvé depuis le tiroir de la session active.
     *
     * @throws \DomainException
     */
    public function executeExpense(Expense $expense, CashSession $session, User $cashier): void
    {
        if (CashSessionStatus::Opened !== $session->getStatus()) {
            throw new \DomainException('Votre session de caisse n\'est pas ouverte.');
        }
        if (ExpenseStatus::Pending !== $expense->getStatus()) {
            throw new \DomainException('Ce bon de décaissement a déjà été traité.');
        }
        $currency = $expense->getCurrency() ?? throw new \DomainException('Devise de la dépense invalide.');
        $amount = (float) $expense->getAmount();
        $balances = $this->computeSessionTheoreticalBalances($session);
        $available = $balances['byCurrency'][(string) $currency->getCode()]['expected'] ?? 0.0;
        if ($available < $amount) {
            throw new \DomainException(sprintf(
                'Solde insuffisant en %s dans votre tiroir (%s %s disponibles pour %s %s demandés).',
                $currency->getCode(),
                number_format($available, 2, ',', ' '),
                $currency->getCode(),
                number_format($amount, 2, ',', ' '),
                $currency->getCode()
            ));
        }
        $expense->setStatus(ExpenseStatus::Paid)
            ->setCashRegister($session->getCashRegister())
            ->setConfirmedBy($cashier);
        $operation = (new FinancialOperation())
            ->setCashSession($session)
            ->setType(FlowType::Out)
            ->setReferenceType(FinancialReferenceType::Expense)
            ->setReferenceId((int) $expense->getId())
            ->setAmount(number_format($amount, 2, '.', ''))
            ->setCurrency($currency)
            ->setCreatedBy($cashier)
            ->setDescription(sprintf('Décaissement : %s (%s)', $expense->getName(), $expense->getDescription() ?? 'Bon validé'));
        $this->em->persist($operation);
        $this->auditLogger->log(
            action: AuditAction::Update,
            entityName: 'Expense',
            entityId: $expense->getId(),
            oldValues: ['status' => ExpenseStatus::Pending->value],
            newValues: ['status' => ExpenseStatus::Paid->value, 'amount' => $expense->getAmount(), 'currency' => $currency->getCode()],
            actor: $cashier,
            flush: false
        );
        $this->em->flush();
    }
    private function getConfirmedPaidTotal(Agency $agency, PaymentType $type, string $reference): float
    {
        $total = $this->em->createQueryBuilder()
            ->select('COALESCE(SUM(p.amount), 0)')
            ->from(AgencyPayment::class, 'p')
            ->andWhere('p.agency = :agency')
            ->andWhere('p.type = :type')
            ->andWhere('p.reference = :ref')
            ->andWhere('p.status = :confirmed')
            ->setParameter('agency', $agency)
            ->setParameter('type', $type)
            ->setParameter('ref', $reference)
            ->setParameter('confirmed', PaymentStatus::Confirmed)
            ->getQuery()
            ->getSingleScalarResult();
        return (float) $total;
    }

    /**
     * Liste les bons de décaissement en attente (Pending) destinés au guichet du caissier.
     *
     * @return list<Expense>
     */
    public function getPendingExpensesForCashier(User $cashier): array
    {
        $agency = $cashier->getAgency();
        $branch = $cashier->getBranch();
        $session = $this->findCurrentSessionForCashier($cashier);
        $register = $session?->getCashRegister();

        $qb = $this->em->createQueryBuilder()
            ->select('e', 'cur', 'cb', 'br', 'cr')
            ->from(Expense::class, 'e')
            ->join('e.currency', 'cur')
            ->join('e.createdBy', 'cb')
            ->join('e.branch', 'br')
            ->leftJoin('e.cashRegister', 'cr')
            ->andWhere('e.agency = :agency')
            ->andWhere('e.status = :pending')
            ->setParameter('agency', $agency)
            ->setParameter('pending', ExpenseStatus::Pending)
            ->orderBy('e.createdAt', 'DESC');

        if (null !== $branch) {
            $qb->andWhere('e.branch = :branch')->setParameter('branch', $branch);
        }

        if (null !== $register) {
            $qb->andWhere('(e.cashRegister = :register OR e.cashRegister IS NULL)')
                ->setParameter('register', $register);
        }

        return $qb->getQuery()->getResult();
    }


    /**
     * Liste les mouvements financiers (FinancialOperation) d'une session donnée.
     *
     * @return list<FinancialOperation>
     */
    public function getSessionOperations(CashSession $session): array
    {
        return $this->em->createQueryBuilder()
            ->select('fo', 'cur', 'cb')
            ->from(FinancialOperation::class, 'fo')
            ->join('fo.currency', 'cur')
            ->join('fo.createdBy', 'cb')
            ->andWhere('fo.cashSession = :session')
            ->setParameter('session', $session)
            ->orderBy('fo.createdAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    private function generateRegisterCode(Agency $agency, Branch $branch): string
    {
        $cityPrefix = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', (string) $branch->getCity()) ?: 'AGY', 0, 3));
        $repo = $this->em->getRepository(CashRegister::class);
        $index = 1;

        do {
            $candidate = sprintf('CSH-%s-%02d', $cityPrefix, $index);
            ++$index;
        } while (null !== $repo->findOneBy(['agency' => $agency, 'code' => $candidate]));

        return $candidate;
    }


    /**
     * Active ou désactive un guichet physique (réservé à l'Admin d'agence / General Manager).
     *
     * @throws \DomainException
     */
    public function toggleRegisterStatus(CashRegister $register, User $actor): void
    {
        if (ActiveStatus::Active === $register->getStatus()) {
            $busyCount = (int) $this->em->createQueryBuilder()
                ->select('COUNT(cs.id)')
                ->from(CashSession::class, 'cs')
                ->andWhere('cs.cashRegister = :reg')
                ->andWhere('cs.status IN (:st)')
                ->setParameter('reg', $register)
                ->setParameter('st', [CashSessionStatus::Pending->value, CashSessionStatus::Opened->value])
                ->getQuery()
                ->getSingleScalarResult();

            if ($busyCount > 0) {
                throw new \DomainException(sprintf('Impossible de désactiver le guichet [%s] tant qu\'une session est ouverte ou en attente.', $register->getCode()));
            }
            $register->setStatus(ActiveStatus::Inactive);
        } else {
            $register->setStatus(ActiveStatus::Active);
        }

        $this->auditLogger->log(
            action: AuditAction::Update,
            entityName: 'CashRegister',
            entityId: $register->getId(),
            oldValues: ['code' => $register->getCode()],
            newValues: ['code' => $register->getCode(), 'status' => $register->getStatus()->value],
            actor: $actor,
            flush: false
        );

        $this->em->flush();
    }

    /**
     * Garantit que chaque devise active de l'agence possède une ligne CashSessionBalance sur la session.
     */
    public function ensureSessionBalances(CashSession $session): void
    {
        $agency = $session->getCashRegister()?->getAgency();
        if (null === $agency) {
            return;
        }

        $existingBalances = $this->em->getRepository(CashSessionBalance::class)->findBy([
            'cashSession' => $session,
        ]);

        $existingCurrencyIds = [];
        foreach ($existingBalances as $bal) {
            if (null !== $bal->getCurrency()) {
                $existingCurrencyIds[(int) $bal->getCurrency()->getId()] = true;
            }
        }

        $added = false;
        foreach ($this->getAgencyActiveCurrencies($agency) as $currency) {
            if (isset($existingCurrencyIds[(int) $currency->getId()])) {
                continue;
            }

            $balance = (new CashSessionBalance())
                ->setCashSession($session)
                ->setCurrency($currency)
                ->setOpeningBalanceExpected('0.00')
                ->setOpeningBalanceDeclared('0.00')
                ->setOpenBalanceDifference('0.00');

            $session->addBalance($balance);
            $this->em->persist($balance);
            $added = true;
        }

        if ($added) {
            $this->em->flush();
        }
    }
}
