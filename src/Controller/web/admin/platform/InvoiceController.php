<?php

declare(strict_types=1);

namespace App\Controller\web\admin\platform;

use App\Controller\web\admin\AbstractAdminController;
use App\Dto\admin\platform\FeeRuleFormData;
use App\Dto\admin\platform\InstallmentPaymentData;
use App\Entity\Invoice;
use App\Entity\PlatformFeeRule;
use App\Enum\FeeType;
use App\Enum\Scope;
use App\Form\platform\FeeRuleFormType;
use App\Form\platform\InstallmentPaymentType;
use App\Service\PlatformInvoiceService;
use App\Service\PlatformSubscriptionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;


final class InvoiceController extends AbstractAdminController
{
    public function __construct(
        private readonly PlatformInvoiceService $invoiceService,
        private readonly PlatformSubscriptionService $subscriptionService,
        private readonly EntityManagerInterface $em,
    ) {}

    protected function scope(): Scope
    {
        return Scope::Platform;
    }

    #[Route('/admin/platform/invoices', name: 'admin_platform_invoice_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyAccessUnlessGranted('invoice.view');
        $this->actor();

        $filterForm = $this->createFormBuilder(null, ['method' => 'GET', 'csrf_protection' => false])
            ->add('agency', \App\Form\platform\AgencyAutocompleteField::class, [
                'label'    => 'Agence Compte',
                'required' => false,
            ])
            ->getForm();
        $filterForm->handleRequest($request);

        /** @var \App\Entity\Agency|null $selectedAgency */
        $selectedAgency = $filterForm->get('agency')->getData();

        $filters = [
            'agency' => $selectedAgency,
            'status' => (string) $request->query->get('status', ''),
            'type'   => (string) $request->query->get('type', ''),
            'from'   => (string) $request->query->get('from', ''),
            'to'     => (string) $request->query->get('to', ''),
        ];

        return $this->render('admin/platform/invoice/index.html.twig', [
            'page'        => 'invoice',
            'active_tab'  => (string) $request->query->get('tab', 'invoices'),
            'filter_form' => $filterForm->createView(),
        ] + $this->invoiceService->getOverview($filters));
    }


    #[Route('/admin/platform/invoices/{id}', name: 'admin_platform_invoice_show', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function show(int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted('invoice.view');
        $actor = $this->actor();

        $invoice = $this->em->getRepository(Invoice::class)->find($id);
        if (!$invoice instanceof Invoice) {
            throw $this->createNotFoundException('Facture introuvable.');
        }

        $balanceDue = (float) $invoice->getBalanceDue();
        $paymentFormView = null;

        if ($balanceDue > 0 && $this->isGranted('invoice.write')) {
            $payDto = new InstallmentPaymentData();
            $payDto->amount = $balanceDue;
            $payDto->startAt = new \DateTimeImmutable();

            $payForm = $this->createForm(InstallmentPaymentType::class, $payDto);
            $payForm->handleRequest($request);

            if ($payForm->isSubmitted() && $payForm->isValid()) {
                try {
                    $this->subscriptionService->recordInstallmentPayment(
                        $actor,
                        $invoice,
                        (float) $payDto->amount,
                        $payDto->paymentMethod->value,
                        $payDto->startAt?->setTime(0, 0, 0)
                    );
                    $this->addFlash('success', sprintf(
                        'Encaissement de %s %s enregistré avec succès.',
                        number_format((float) $payDto->amount, 2, ',', ' '),
                        $invoice->getCurrency()?->getCode()
                    ));

                    return $this->redirectToRoute('admin_platform_invoice_show', ['id' => $invoice->getId()]);
                } catch (\Throwable $e) {
                    $this->addFlash('error', $e->getMessage());
                }
            }

            $paymentFormView = $payForm->createView();
        }

        return $this->render('admin/platform/invoice/show.html.twig', [
            'page'         => 'invoice',
            'payment_form' => $paymentFormView,
        ] + $this->invoiceService->getInvoiceDetail($invoice));
    }

    #[Route('/admin/platform/invoices/{id}/print', name: 'admin_platform_invoice_print', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function printReceipt(int $id): Response
    {
        $this->denyAccessUnlessGranted('invoice.view');
        $this->actor();

        $invoice = $this->em->getRepository(Invoice::class)->find($id);
        if (!$invoice instanceof Invoice) {
            throw $this->createNotFoundException('Facture introuvable.');
        }

        return $this->render('admin/platform/invoice/print.html.twig', [
            'page' => 'invoice',
        ] + $this->invoiceService->getInvoiceDetail($invoice));
    }

    #[Route('/admin/platform/invoices/{id}/pdf', name: 'admin_platform_invoice_pdf', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function generatePdf(int $id): Response
    {
        $this->denyAccessUnlessGranted('invoice.view');
        $invoice = $this->em->getRepository(Invoice::class)->find($id);
        if (!$invoice instanceof Invoice) {
            throw $this->createNotFoundException('Facture introuvable.');
        }

        return $this->redirectToRoute('admin_platform_invoice_receipt', [
            'invoiceNumber' => $invoice->getInvoiceNumber(),
        ]);
    }


    #[Route('/admin/platform/fee-rules/add', name: 'admin_platform_fee_rule_add', methods: ['GET', 'POST'])]
    public function addRule(Request $request): Response
    {
        $this->denyAccessUnlessGranted('commission.write');
        $actor = $this->actor();

        $dto = new FeeRuleFormData();
        $form = $this->createForm(FeeRuleFormType::class, $dto);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $rule = (new PlatformFeeRule())
                ->setSourceType($dto->sourceType)
                ->setFeeType($dto->feeType)
                ->setValue(number_format((float) $dto->value, 4, '.', ''))
                ->setCurrency(FeeType::Fixed === $dto->feeType ? $dto->currency : null)
                ->setAgency($dto->agency)
                ->setIsActive($dto->isActive)
                ->setCreatedBy($actor);

            $this->em->persist($rule);
            $this->em->flush();

            $this->addFlash('success', 'La règle de facturation sur trafic a été créée.');
            return $this->redirectToRoute('admin_platform_invoice_index', ['tab' => 'rules']);
        }

        return $this->render('admin/platform/invoice/fee_rule_form.html.twig', [
            'page'    => 'invoice',
            'is_edit' => false,
            'form'    => $form->createView(),
        ]);
    }

    #[Route('/admin/platform/fee-rules/{id}/edit', name: 'admin_platform_fee_rule_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function editRule(int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted('commission.write');
        $this->actor();

        $rule = $this->em->getRepository(PlatformFeeRule::class)->find($id);
        if (!$rule instanceof PlatformFeeRule) {
            throw $this->createNotFoundException('Règle de commission introuvable.');
        }

        $dto = new FeeRuleFormData();
        $dto->sourceType = $rule->getSourceType();
        $dto->feeType = $rule->getFeeType();
        $dto->value = (float) $rule->getValue();
        $dto->currency = $rule->getCurrency();
        $dto->agency = $rule->getAgency();
        $dto->isActive = $rule->isActive();

        $form = $this->createForm(FeeRuleFormType::class, $dto);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $rule
                ->setSourceType($dto->sourceType)
                ->setFeeType($dto->feeType)
                ->setValue(number_format((float) $dto->value, 4, '.', ''))
                ->setCurrency(FeeType::Fixed === $dto->feeType ? $dto->currency : null)
                ->setAgency($dto->agency)
                ->setIsActive($dto->isActive);

            $this->em->flush();

            $this->addFlash('success', 'Le barème de redevance technique a été mis à jour.');
            return $this->redirectToRoute('admin_platform_invoice_index', ['tab' => 'rules']);
        }

        return $this->render('admin/platform/invoice/fee_rule_form.html.twig', [
            'page'    => 'invoice',
            'is_edit' => true,
            'rule'    => $rule,
            'form'    => $form->createView(),
        ]);
    }

    #[Route('/admin/platform/fee-rules/{id}/toggle', name: 'admin_platform_fee_rule_toggle', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function toggleRule(int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted('commission.write');
        $this->actor();

        if (!$this->isCsrfTokenValid('toggle_fee_rule_' . $id, (string) $request->request->get('_token'))) {
            throw new BadRequestHttpException('Jeton CSRF invalide.');
        }

        $rule = $this->em->getRepository(PlatformFeeRule::class)->find($id);
        if (!$rule instanceof PlatformFeeRule) {
            throw $this->createNotFoundException('Règle introuvable.');
        }

        $rule->setIsActive(!$rule->isActive());
        $this->em->flush();
        $this->addFlash('success', 'Le statut opérationnel du barème a été modifié.');
        return $this->redirectToRoute('admin_platform_invoice_index', ['tab' => 'rules']);
    }
}
