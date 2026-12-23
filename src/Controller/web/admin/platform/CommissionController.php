<?php

declare(strict_types=1);

namespace App\Controller\web\admin\platform;

use App\Controller\web\admin\AbstractAdminController;
use App\Dto\admin\platform\CommissionPayoutFormData;
use App\Dto\admin\platform\CommissionRuleFormData;
use App\Entity\CommissionPayment;
use App\Entity\CommissionRule;
use App\Entity\User;
use App\Enum\CommissionStatus;
use App\Enum\Scope;
use App\Form\platform\CommissionPayoutFormType;
use App\Form\platform\CommissionRuleFormType;
use App\Form\platform\CommissionUserAutocompleteField;
use App\Service\PlatformCommissionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class CommissionController extends AbstractAdminController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PlatformCommissionService $commissionService,
    ) {}

    protected function scope(): Scope
    {
        return Scope::Platform;
    }

    #[Route('/admin/platform/commissions', name: 'admin_platform_commission_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyAccessUnlessGranted('commission.view');
        $this->actor();

        $activeTab = (string) $request->query->get('tab', 'commissions');

        $commFilterForm = $this->createFormBuilder(null, ['method' => 'GET', 'csrf_protection' => false])
            ->add('user', CommissionUserAutocompleteField::class, [
                'label'    => 'Bénéficiaire (Apporteur / Parrain)',
                'required' => false,
            ])
            ->getForm();
        $commFilterForm->handleRequest($request);

        $payFilterForm = $this->createFormBuilder(null, ['method' => 'GET', 'csrf_protection' => false])
            ->add('pay_user', CommissionUserAutocompleteField::class, [
                'label'    => 'Bénéficiaire Payé',
                'required' => false,
            ])
            ->getForm();
        $payFilterForm->handleRequest($request);

        $filters = [
            'user'        => $commFilterForm->get('user')->getData(),
            'source_type' => (string) $request->query->get('source_type', ''),
            'status'      => (string) $request->query->get('status', ''),
            'pay_user'    => $payFilterForm->get('pay_user')->getData(),
            'pay_status'  => (string) $request->query->get('pay_status', ''),
            'pay_from'    => (string) $request->query->get('pay_from', ''),
            'pay_to'      => (string) $request->query->get('pay_to', ''),
        ];

        $overview = $this->commissionService->getOverview($filters);

        if ($overview['pay_filters']['has_active']) {
            $activeTab = 'payments';
        } elseif ($overview['comm_filters']['has_active']) {
            $activeTab = 'commissions';
        }

        return $this->render('admin/platform/commission/index.html.twig', [
            'page'             => 'commission',
            'active_tab'       => $activeTab,
            'comm_filter_form' => $commFilterForm->createView(),
            'pay_filter_form'  => $payFilterForm->createView(),
        ] + $overview);
    }

    #[Route('/admin/platform/commissions/rules/add', name: 'admin_platform_commission_rule_add', methods: ['GET', 'POST'])]
    public function addRule(Request $request): Response
    {
        $this->denyAccessUnlessGranted('commission.write');
        $actor = $this->actor();

        $dto = new CommissionRuleFormData();
        $form = $this->createForm(CommissionRuleFormType::class, $dto);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $rule = (new CommissionRule())
                ->setName(trim((string) $dto->name))
                ->setSourceType($dto->sourceType)
                ->setLevel($dto->level)
                ->setMaxLevel(max($dto->level, $dto->maxLevel))
                ->setPercentage(number_format($dto->percentage, 2, '.', ''))
                ->setDescription($dto->description)
                ->setIsActive($dto->isActive)
                ->setCreatedBy($actor);

            $this->em->persist($rule);
            $this->em->flush();

            $this->addFlash('success', sprintf('La règle de commission [%s] a été créée.', $rule->getName()));
            return $this->redirectToRoute('admin_platform_commission_index', ['tab' => 'rules']);
        }

        return $this->render('admin/platform/commission/rule_form.html.twig', [
            'page'    => 'commission',
            'is_edit' => false,
            'form'    => $form->createView(),
        ]);
    }

    #[Route('/admin/platform/commissions/rules/{id}/edit', name: 'admin_platform_commission_rule_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function editRule(int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted('commission.write');
        $this->actor();

        $rule = $this->em->getRepository(CommissionRule::class)->find($id);
        if (!$rule instanceof CommissionRule) {
            throw $this->createNotFoundException('Règle de commission introuvable.');
        }

        $dto = new CommissionRuleFormData();
        $dto->name = $rule->getName();
        $dto->sourceType = $rule->getSourceType();
        $dto->level = (int) $rule->getLevel();
        $dto->maxLevel = (int) $rule->getMaxLevel();
        $dto->percentage = (float) $rule->getPercentage();
        $dto->description = $rule->getDescription();
        $dto->isActive = $rule->isActive();

        $form = $this->createForm(CommissionRuleFormType::class, $dto);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $rule
                ->setName(trim((string) $dto->name))
                ->setSourceType($dto->sourceType)
                ->setLevel($dto->level)
                ->setMaxLevel(max($dto->level, $dto->maxLevel))
                ->setPercentage(number_format($dto->percentage, 2, '.', ''))
                ->setDescription($dto->description)
                ->setIsActive($dto->isActive);

            $this->em->flush();
            $this->addFlash('success', sprintf('La règle [%s] a été mise à jour.', $rule->getName()));

            return $this->redirectToRoute('admin_platform_commission_index', ['tab' => 'rules']);
        }

        return $this->render('admin/platform/commission/rule_form.html.twig', [
            'page'    => 'commission',
            'is_edit' => true,
            'rule'    => $rule,
            'form'    => $form->createView(),
        ]);
    }

    #[Route('/admin/platform/commissions/rules/{id}/toggle', name: 'admin_platform_commission_rule_toggle', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function toggleRuleStatus(int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted('commission.write');
        $this->actor();

        if (!$this->isCsrfTokenValid('toggle_comm_rule_' . $id, (string) $request->request->get('_token'))) {
            throw new BadRequestHttpException('Jeton CSRF invalide.');
        }

        $rule = $this->em->getRepository(CommissionRule::class)->find($id);
        if (!$rule instanceof CommissionRule) {
            throw $this->createNotFoundException('Règle de commission introuvable.');
        }

        $newState = !$rule->isActive();
        $rule->setIsActive($newState);

        // Si on active cette règle, désactiver toute autre règle active sur la même paire (sourceType + level)
        if ($newState) {
            $conflicts = $this->em->getRepository(CommissionRule::class)->findBy([
                'sourceType' => $rule->getSourceType(),
                'level'      => $rule->getLevel(),
                'isActive'   => true,
            ]);
            foreach ($conflicts as $conflict) {
                if ($conflict->getId() !== $rule->getId()) {
                    $conflict->setIsActive(false);
                }
            }
        }

        $this->em->flush();

        $this->addFlash('success', sprintf(
            'La règle [%s] a été %s.',
            $rule->getName(),
            $newState ? 'activée' : 'désactivée'
        ));

        return $this->redirectToRoute('admin_platform_commission_index', ['tab' => 'rules']);
    }


    #[Route('/admin/platform/commissions/pay', name: 'admin_platform_commission_pay', methods: ['GET', 'POST'])]
    public function payCommissions(Request $request): Response
    {
        $this->denyAccessUnlessGranted('commission.write');

        $dto = new CommissionPayoutFormData();
        $dto = new CommissionPayoutFormData();
        $dto->currency = $this->em->getRepository(\App\Entity\Currency::class)->findOneBy(['code' => 'USD']);

        $form = $this->createForm(CommissionPayoutFormType::class, $dto);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $beneficiaryId = (int) ($dto->user?->getId() ?? 0);
            $currencyId = (int) ($dto->currency?->getId() ?? 0);

            // Vérification rapide AVANT toute transaction : le bénéficiaire a-t-il des commissions Approved ?
            $approvedCount = (int) $this->em->createQueryBuilder()
                ->select('COUNT(c.id)')
                ->from(\App\Entity\Commission::class, 'c')
                ->andWhere('IDENTITY(c.user) = :uid')
                ->andWhere('IDENTITY(c.currency) = :cid')
                ->andWhere('c.status = :approved')
                ->setParameter('uid', $beneficiaryId)
                ->setParameter('cid', $currencyId)
                ->setParameter('approved', CommissionStatus::Approved)
                ->getQuery()
                ->getSingleScalarResult();

            if (0 === $approvedCount) {
                $this->addFlash('warning', 'Aucune commission approuvée n\'est prête à être payée pour ce bénéficiaire dans cette devise.');
                return $this->redirectToRoute('admin_platform_commission_pay');
            }

            try {
                $actor = $this->actor();
                $payment = $this->commissionService->executeUserPayout(
                    $dto->user,
                    $dto->currency,
                    $dto->method,
                    $actor
                );

                $this->addFlash('success', sprintf(
                    'Ordre de versement [%s] exécuté (%s %s) pour %s.',
                    $payment->getReference(),
                    number_format((float) $payment->getAmount(), 2, ',', ' '),
                    $payment->getCurrency()?->getCode(),
                    $payment->getUser()?->getFullName()
                ));

                return $this->redirectToRoute('admin_platform_commission_payment_show', ['id' => $payment->getId()]);
            } catch (\Throwable $e) {
                $this->addFlash('error', $e->getMessage());
                return $this->redirectToRoute('admin_platform_commission_pay');
            }
        }

        $this->actor();

        // Aperçu des 15 plus gros soldes approuvés prêts au décaissement
        /** @var list<array{userId: int, firstname: string, lastname: string, code: string, currencyCode: string, approvedTotal: string}> $payableBalances */
        $payableBalances = $this->em->createQueryBuilder()
            ->select(
                'u.id AS userId',
                'u.firstname AS firstname',
                'u.lastname AS lastname',
                'u.code AS code',
                'cur.code AS currencyCode',
                'COALESCE(SUM(c.amount), 0) AS approvedTotal'
            )
            ->from(\App\Entity\Commission::class, 'c')
            ->join('c.user', 'u')
            ->join('c.currency', 'cur')
            ->andWhere('c.status = :approved')
            ->groupBy('u.id', 'u.firstname', 'u.lastname', 'u.code', 'cur.code')
            ->orderBy('approvedTotal', 'DESC')
            ->setMaxResults(15)
            ->setParameter('approved', CommissionStatus::Approved)
            ->getQuery()
            ->getResult();

        return $this->render('admin/platform/commission/payment_form.html.twig', [
            'page'             => 'commission',
            'form'             => $form->createView(),
            'payable_balances' => $payableBalances,
        ]);
    }


    #[Route('/admin/platform/commissions/payments/{id}/show', name: 'admin_platform_commission_payment_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function showPaymentReceipt(int $id): Response
    {
        $this->denyAccessUnlessGranted('commission.view');
        $this->actor();

        $payment = $this->em->getRepository(CommissionPayment::class)->find($id);
        if (!$payment instanceof CommissionPayment) {
            throw $this->createNotFoundException('Quittance de paiement introuvable.');
        }

        $items = [];
        foreach ($payment->getItems() as $item) {
            $comm = $item->getCommission();
            $items[] = [
                'commission_id' => (int) ($comm?->getId() ?? 0),
                'reference'     => (string) ($comm?->getReference() ?? '—'),
                'sourceType'    => $comm?->getSourceType()->value ?? '—',
                'sourceId'      => (int) ($comm?->getSourceId() ?? 0),
                'level'         => (int) ($comm?->getLevel() ?? 1),
                'amount'        => (float) $item->getAmount(),
            ];
        }

        return $this->render('admin/platform/commission/payment_show.html.twig', [
            'page'    => 'commission',
            'payment' => [
                'id'        => (int) $payment->getId(),
                'user_name' => $payment->getUser()?->getFullName() ?? '—',
                'user_code' => (string) ($payment->getUser()?->getCode() ?? ''),
                'method'    => (string) $payment->getMethod(),
                'reference' => (string) $payment->getReference(),
                'amount'    => (float) $payment->getAmount(),
                'currency'  => (string) ($payment->getCurrency()?->getCode() ?? 'USD'),
                'paidAt'    => $payment->getPaidAt() ?? $payment->getCreatedAt(),
                'status'    => $payment->getStatus()->value,
            ],
            'items'   => $items,
        ]);
    }

    #[Route('/admin/platform/commissions/user/{userId}/approve-all', name: 'admin_platform_commission_approve_all', requirements: ['userId' => '\d+'], methods: ['POST'])]
    public function approveAllPendingForUser(int $userId, Request $request): Response
    {
        $this->denyAccessUnlessGranted('commission.write');
        $actor = $this->actor();

        if (!$this->isCsrfTokenValid('approve_user_comm_' . $userId, (string) $request->request->get('_token'))) {
            throw new BadRequestHttpException('Jeton CSRF invalide.');
        }

        $user = $this->em->getRepository(User::class)->find($userId);
        if (!$user instanceof User) {
            throw $this->createNotFoundException('Utilisateur introuvable.');
        }

        $count = (int) $this->em->createQueryBuilder()
            ->update(\App\Entity\Commission::class, 'c')
            ->set('c.status', ':approved')
            ->set('c.approvedAt', ':now')
            ->set('c.approvedBy', ':actor')
            ->where('c.user = :user')
            ->andWhere('c.status = :pending')
            ->setParameter('approved', CommissionStatus::Approved)
            ->setParameter('now', new \DateTimeImmutable())
            ->setParameter('actor', $actor)
            ->setParameter('user', $user)
            ->setParameter('pending', CommissionStatus::Pending)
            ->getQuery()
            ->execute();

        $this->addFlash('success', sprintf('%d commission(s) de %s ont été approuvées.', $count, $user->getFullName()));
        return $this->redirectToRoute('admin_platform_commission_index');
    }

    #[Route('/admin/platform/commissions/approve-global-network', name: 'admin_platform_commission_approve_global_network', methods: ['POST'])]
    public function approveGlobalNetworkPending(Request $request): Response
    {
        $this->denyAccessUnlessGranted('commission.write');
        $actor = $this->actor();

        if (!$this->isCsrfTokenValid('approve_global_commissions', (string) $request->request->get('_token'))) {
            throw new BadRequestHttpException('Jeton CSRF invalide.');
        }

        $updated = $this->commissionService->approveEligibleNetworkCommissions($actor);

        $this->addFlash('success', sprintf(
            'Approbation globale exécutée : %d commission(s) ayant dépassé les 7 jours de carence ont été validées.',
            $updated
        ));

        return $this->redirectToRoute('admin_platform_commission_index');
    }


    #[Route('/admin/platform/commissions/beneficiary/{id}/suspend', name: 'admin_platform_commission_beneficiary_suspend', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function suspendBeneficiary(int $id, Request $request, \App\Service\AuditLogger $auditLogger): Response
    {
        $this->denyAccessUnlessGranted('commission.write');
        $actor = $this->actor();

        if (!$this->isCsrfTokenValid('suspend_comm_user_' . $id, (string) $request->request->get('_token'))) {
            throw new \Symfony\Component\HttpKernel\Exception\BadRequestHttpException('Jeton CSRF invalide.');
        }

        $targetUser = $this->em->getRepository(\App\Entity\User::class)->find($id);
        if (!$targetUser instanceof \App\Entity\User) {
            throw $this->createNotFoundException('Bénéficiaire introuvable.');
        }

        if ($targetUser->isActive()) {
            $targetUser->setIsActive(false);
            $targetUser->setIsOnline(false);

            $auditLogger->log(
                action: \App\Enum\AuditAction::Update,
                entityName: 'User',
                entityId: $targetUser->getId(),
                oldValues: ['isActive' => true],
                newValues: ['isActive' => false, 'reason' => 'Non-émargement de commission versée'],
                actor: $actor,
                flush: false,
            );

            $this->em->flush();
            $this->addFlash('success', sprintf('Le compte de %s a été suspendu (commissions et paiements bloqués).', $targetUser->getFullName()));
        }

        return $this->redirectToRoute('admin_platform_commission_index', ['tab' => 'payments']);
    }
}
