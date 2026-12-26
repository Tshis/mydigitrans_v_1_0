<?php

declare(strict_types=1);

namespace App\Controller\web\admin\platform;

use App\Controller\web\admin\AbstractAdminController;
use App\Entity\Subscription;
use App\Enum\Scope;
use App\Form\platform\SubscriptionFormType;
use App\Service\PlatformSubscriptionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class SubscriptionController extends AbstractAdminController
{
    public function __construct(
        private readonly PlatformSubscriptionService $subscriptionService,
        private readonly EntityManagerInterface $em,
    ) {}

    protected function scope(): Scope
    {
        return Scope::Platform;
    }

    #[Route('/admin/platform/subscriptions', name: 'admin_platform_subscription_index', methods: ['GET'])]
    public function index(Request $request, \Symfony\Component\Form\FormFactoryInterface $formFactory): Response
    {
        $this->denyAccessUnlessGranted('plan.view');
        $this->actor();

        $filterForm = $formFactory->createNamedBuilder('', options: [
            'method'          => 'GET',
            'csrf_protection' => false,
        ])
            ->add('agency', \App\Form\platform\AgencyAutocompleteField::class, [
                'label'    => 'Agence Compte',
                'required' => false,
            ])
            ->getForm();
        $filterForm->handleRequest($request);

        /** @var \App\Entity\Agency|null $selectedAgency */
        $selectedAgency = $filterForm->get('agency')->getData();
        if (!$selectedAgency instanceof \App\Entity\Agency && ($agencyId = $request->query->getInt('agency', 0)) > 0) {
            $selectedAgency = $this->em->getRepository(\App\Entity\Agency::class)->find($agencyId);
        }

        $filters = [
            'agency'  => $selectedAgency,
            'plan_id' => (int) $request->query->get('plan_id', 0),
            'status'  => (string) $request->query->get('status', ''),
        ];

        $overview = $this->subscriptionService->getOverview($filters);
        $overview['sub_filters']['has_active'] = ($overview['sub_filters']['has_active'] ?? false) || (null !== $selectedAgency);

        return $this->render('admin/platform/subscription/index.html.twig', [
            'page'        => 'subscription',
            'filter_form' => $filterForm->createView(),
        ] + $overview);
    }





    #[Route('/admin/platform/subscriptions/add', name: 'admin_platform_subscription_add', methods: ['GET', 'POST'])]
    public function add(Request $request): Response
    {
        $this->denyAccessUnlessGranted('plan.write');
        $actor = $this->actor();

        $now = new \DateTimeImmutable();
        $dto = new \App\Dto\admin\platform\SubscriptionFormData();
        $dto->startAt = $now;
        $dto->endAt = $now->modify('+30 days');

        $agencyId = $request->query->getInt('agency', 0);
        if ($agencyId > 0) {
            $dto->agency = $this->em->getRepository(\App\Entity\Agency::class)->find($agencyId);
        }


        $form = $this->createForm(SubscriptionFormType::class, $dto, [
            'is_renewal' => false,
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $actor = $this->actor();
                $sub = $this->subscriptionService->createOrRenewFromDto($actor, $dto);
                $this->addFlash('success', 'La souscription et sa facture acquittée ont été enregistrées avec succès.');

                return $this->redirectToRoute('admin_platform_agency_invoices', [
                    'code' => $sub->getAgency()?->getCode(),
                ]);
            } catch (\Throwable $e) {
                $this->addFlash('error', $e->getMessage());
            }
        }

        return $this->render('admin/platform/subscription/add.html.twig', [
            'page'       => 'subscription',
            'is_renewal' => false,
            'form'       => $form->createView(),
        ]);
    }

    #[Route('/admin/platform/subscriptions/{id}/renew', name: 'admin_platform_subscription_renew', methods: ['GET', 'POST'])]
    public function renew(int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted('plan.write');
        $actor = $this->actor();

        $current = $this->em->getRepository(Subscription::class)->find($id);
        if (!$current instanceof Subscription) {
            throw $this->createNotFoundException('Souscription introuvable.');
        }

        $linkedPayment = $this->em->getRepository(\App\Entity\SubscriptionPayment::class)->findOneBy([
            'subscription' => $current,
        ]);
        $openInvoice = $linkedPayment?->getInvoice();
        if ($openInvoice instanceof \App\Entity\Invoice && (float) $openInvoice->getBalanceDue() > 0) {
            $this->addFlash('info', sprintf(
                'Cette souscription a déjà une facture en cours (%s) avec un solde restant de %s %s.',
                $openInvoice->getInvoiceNumber(),
                number_format((float) $openInvoice->getBalanceDue(), 2, ',', ' '),
                $openInvoice->getCurrency()?->getCode()
            ));

            return $this->redirectToRoute('admin_platform_invoice_show', [
                'id' => $openInvoice->getId(),
            ]);
        }


        $now = new \DateTimeImmutable();
        $baseEnd = $current->getEndAt() ?? $now;
        $suggestedStart = $baseEnd > $now ? $baseEnd : $now;
        $days = (int) ($current->getPlan()?->getDurationDays() ?? 30);
        $basePrice = (float) ($current->getPlan()?->getPrice() ?? 0);

        $agency = $current->getAgency();
        $eligibleDiscount = null !== $agency
            ? $this->subscriptionService->findEligibleLaunchDiscount($agency, $now)
            : null;

        $netPrice = $basePrice;
        if (null !== $eligibleDiscount) {
            $val = (float) $eligibleDiscount->getValue();
            $deduction = \App\Enum\FeeType::Percent === $eligibleDiscount->getType()
                ? round(($basePrice * $val) / 100, 2)
                : min($basePrice, round($val, 2));
            $netPrice = max(0.0, $basePrice - $deduction);
        }

        $dto = new \App\Dto\admin\platform\SubscriptionFormData();
        $dto->agency = $agency;
        $dto->plan = $current->getPlan();
        $dto->startAt = $suggestedStart;
        $dto->endAt = $suggestedStart->modify(sprintf('+%d days', $days));
        $dto->price = $netPrice;
        $dto->discountId = $eligibleDiscount?->getId();

        $form = $this->createForm(SubscriptionFormType::class, $dto, [
            'is_renewal' => true,
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $actor = $this->actor();
                $sub = $this->subscriptionService->createOrRenewFromDto($actor, $dto);
                $this->addFlash('success', sprintf(
                    'La licence de %s a été renouvelée avec succès jusqu\'au %s.',
                    $sub->getAgency()?->getName(),
                    $sub->getEndAt()?->format('d/m/Y')
                ));

                return $this->redirectToRoute('admin_platform_agency_invoices', [
                    'code' => $sub->getAgency()?->getCode(),
                ]);
            } catch (\Throwable $e) {
                $this->addFlash('error', $e->getMessage());
            }
        }

        return $this->render('admin/platform/subscription/add.html.twig', [
            'page'              => 'subscription',
            'is_renewal'        => true,
            'eligible_discount' => $eligibleDiscount,
            'sub'               => [
                'id'          => $current->getId(),
                'agency_name' => $agency?->getName(),
                'country'     => $agency?->getCountry(),
                'price'       => $netPrice,
            ],
            'form'              => $form->createView(),
        ]);
    }



    #[Route('/admin/platform/subscriptions/{id}/cancel-error', name: 'admin_platform_subscription_cancel_error', methods: ['POST'])]
    public function cancelErrorInvoice(int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted('plan.write');
        $this->actor();

        if (!$this->isCsrfTokenValid('cancel_sub_' . $id, (string) $request->request->get('_token'))) {
            throw new BadRequestHttpException('Jeton CSRF invalide.');
        }

        $subscription = $this->em->getRepository(Subscription::class)->find($id);
        if (!$subscription instanceof Subscription) {
            throw $this->createNotFoundException('Souscription introuvable.');
        }

        $this->subscriptionService->cancelSubscription($subscription);
        $this->addFlash('warning', 'La souscription et sa facture associée ont été annulées.');

        return $this->redirectToRoute('admin_platform_subscription_index');
    } //CancelInvoice



    #[Route('/admin/platform/invoices/{invoiceNumber}/receipt', name: 'admin_platform_invoice_receipt', methods: ['GET'])]
    public function invoiceReceipt(string $invoiceNumber): Response
    {
        $this->denyAccessUnlessGranted('invoice.view');
        $this->actor();

        $invoice = $this->em->getRepository(\App\Entity\Invoice::class)->findOneBy([
            'invoiceNumber' => $invoiceNumber,
        ]);
        if (!$invoice instanceof \App\Entity\Invoice) {
            throw $this->createNotFoundException('Facture introuvable.');
        }

        $payment = $this->em->getRepository(\App\Entity\SubscriptionPayment::class)->findOneBy(
            ['invoice' => $invoice],
            ['paidAt' => 'DESC', 'id' => 'DESC']
        );

        $logoPath = $this->getParameter('kernel.project_dir') . '/public/img-core/logo.png';
        $logoBase64 = is_file($logoPath)
            ? 'data:image/png;base64,' . base64_encode((string) file_get_contents($logoPath))
            : null;

        $html = $this->renderView('admin/platform/invoice/print.html.twig', [
            'invoice'     => $invoice,
            'payment'     => $payment,
            'agency'      => $invoice->getAgency(),
            'logo_base64' => $logoBase64,
        ]);

        $options = new \Dompdf\Options();
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', true);

        $dompdf = new \Dompdf\Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        return new Response(
            $dompdf->output(),
            Response::HTTP_OK,
            [
                'Content-Type'        => 'application/pdf',
                'Content-Disposition' => sprintf('inline; filename="Facture-%s.pdf"', $invoice->getInvoiceNumber()),
            ]
        );
    }
}
