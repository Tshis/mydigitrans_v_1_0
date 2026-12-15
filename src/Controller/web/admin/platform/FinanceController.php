<?php

declare(strict_types=1);

namespace App\Controller\web\admin\platform;

use App\Controller\web\admin\AbstractAdminController;
use App\Dto\admin\platform\PlatformDepositFormData;
use App\Dto\admin\platform\PlatformExpenseFormData;
use App\Entity\PlatformBranch;
use App\Enum\PlatformBranchStatus;
use App\Enum\PlatformOperationType;
use App\Enum\Scope;
use App\Form\platform\PlatformDepositFormType;
use App\Form\platform\PlatformExpenseFormType;
use App\Service\PlatformFinanceService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class FinanceController extends AbstractAdminController
{
    public function __construct(
        private readonly PlatformFinanceService $financeService,
        private readonly EntityManagerInterface $em,
    ) {}

    protected function scope(): Scope
    {
        return Scope::Platform;
    }

    #[Route('/admin/platform/finance', name: 'admin_platform_finance_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyAccessUnlessGranted('cash.view');
        $this->actor();

        $sessionFilterForm = $this->createFormBuilder(null, ['method' => 'GET', 'csrf_protection' => false])
            ->add('session_agent', \App\Form\platform\PlatformUserAutocompleteField::class, [
                'label'    => 'Agent / Opérateur Plateforme',
                'required' => false,
            ])
            ->getForm();
        $sessionFilterForm->handleRequest($request);

        /** @var \App\Entity\User|null $selectedAgent */
        $selectedAgent = $sessionFilterForm->get('session_agent')->getData();

        $activeTab = trim((string) $request->query->get('tab', 'operations'));
        $filters = [
            'session_status'     => (string) $request->query->get('session_status', 'opened'),
            'session_agent_user' => $selectedAgent,
            'session_from'       => (string) $request->query->get('session_from', ''),
            'session_to'         => (string) $request->query->get('session_to', ''),
            'op_flow'            => (string) $request->query->get('op_flow', ''),
            'op_nature'          => (string) $request->query->get('op_nature', ''),
            'op_from'            => (string) $request->query->get('op_from', ''),
            'op_to'              => (string) $request->query->get('op_to', ''),
        ];

        return $this->render('admin/platform/finance/index.html.twig', [
            'page'                => 'finance',
            'active_tab'          => $activeTab,
            'session_filter_form' => $sessionFilterForm->createView(),
        ] + $this->financeService->getOverview($filters));
    }



    #[Route('/admin/platform/finance/deposit', name: 'admin_platform_finance_deposit', methods: ['GET', 'POST'])]
    public function deposit(Request $request): Response
    {
        $this->denyAccessUnlessGranted('cash.write');
        $actor = $this->actor();

        $dto = new PlatformDepositFormData();
        $form = $this->createForm(PlatformDepositFormType::class, $dto);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if (PlatformOperationType::SubscriptionPayment === $dto->operationType && null === $dto->invoice) {
                $this->addFlash('error', 'Veuillez sélectionner la facture d\'abonnement associée à cet encaissement.');
                return $this->redirectToRoute('admin_platform_finance_deposit');
            }

            try {
                $this->financeService->recordDeposit(
                    $actor,
                    $dto->operationType,
                    $dto->invoice,
                    (float) $dto->amount,
                    (string) $dto->description
                );

                $this->addFlash('success', sprintf(
                    'Encaissement de %s $ enregistré dans le Grand Livre.',
                    number_format((float) $dto->amount, 2, ',', ' ')
                ));

                return $this->redirectToRoute('admin_platform_finance_index', ['tab' => 'operations']);
            } catch (\Throwable $e) {
                $this->addFlash('error', $e->getMessage());
            }
        }

        return $this->render('admin/platform/finance/payment_form.html.twig', [
            'page' => 'finance',
            'form' => $form->createView(),
        ]);
    }

    #[Route('/admin/platform/finance/expense', name: 'admin_platform_finance_expense', methods: ['GET', 'POST'])]
    public function expense(Request $request): Response
    {
        $this->denyAccessUnlessGranted('cash.write');
        $actor = $this->actor();

        // S'assurer qu'au moins la succursale centrale existe avant d'afficher le formulaire
        $this->financeService->getOrCreateDefaultOpenSession($actor);

        $dto = new PlatformExpenseFormData();
        $dto->platformBranch = $this->em->getRepository(PlatformBranch::class)->findOneBy(
            ['status' => PlatformBranchStatus::Active],
            ['id' => 'ASC']
        );

        $form = $this->createForm(PlatformExpenseFormType::class, $dto);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $this->financeService->recordExpense(
                    $actor,
                    $dto->platformBranch,
                    (string) $dto->name,
                    (float) $dto->amount,
                    (string) $dto->description
                );

                $this->addFlash('success', sprintf(
                    'Dépense [%s] de %s $ enregistrée et débitée du coffre central.',
                    $dto->name,
                    number_format((float) $dto->amount, 2, ',', ' ')
                ));

                return $this->redirectToRoute('admin_platform_finance_index', ['tab' => 'operations']);
            } catch (\Throwable $e) {
                $this->addFlash('error', $e->getMessage());
            }
        }

        return $this->render('admin/platform/finance/expense_form.html.twig', [
            'page' => 'finance',
            'form' => $form->createView(),
        ]);
    }

    #[Route('/admin/platform/finance/sessions/{id}/close', name: 'admin_platform_finance_session_close', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function closeSession(int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted('cash.write');
        $actor = $this->actor();

        if (!$this->isCsrfTokenValid('close_cash_session_' . $id, (string) $request->request->get('_token'))) {
            throw new \Symfony\Component\HttpKernel\Exception\BadRequestHttpException('Jeton CSRF invalide.');
        }

        $session = $this->em->getRepository(\App\Entity\PlatformCashSession::class)->find($id);
        if (!$session instanceof \App\Entity\PlatformCashSession) {
            throw $this->createNotFoundException('Session de caisse introuvable.');
        }

        try {
            $this->financeService->closeAndRotateSession($session, $actor);
            $this->addFlash('success', 'Session clôturée avec succès et reportée sur une nouvelle session active.');
        } catch (\Throwable $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('admin_platform_finance_index', ['tab' => 'sessions']);
    }
}
