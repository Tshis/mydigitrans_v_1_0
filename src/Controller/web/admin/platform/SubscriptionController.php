<?php

declare(strict_types=1);

namespace App\Controller\web\admin\platform;

use App\Controller\web\admin\AbstractAdminController;
use App\Entity\Subscription;
use App\Enum\Scope;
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
    public function index(): Response
    {
        $this->denyAccessUnlessGranted('plan.view');
        $this->actor();

        return $this->render('admin/platform/subscription/index.html.twig', [
            'page' => 'subscription',
        ] + $this->subscriptionService->getOverview());
    }

    #[Route('/admin/platform/subscriptions/add', name: 'admin_platform_subscription_add', methods: ['GET', 'POST'])]
    public function add(Request $request): Response
    {
        $this->denyAccessUnlessGranted('plan.write');
        $actor = $this->actor();

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('platform_subscription_form', (string) $request->request->get('_token'))) {
                throw new BadRequestHttpException('Jeton CSRF invalide.');
            }

            try {

                $sub = $this->subscriptionService->createOrRenewSubscription($actor, $request->request->all());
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
        ] + $this->subscriptionService->getFormOptions());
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

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('platform_subscription_form', (string) $request->request->get('_token'))) {
                throw new BadRequestHttpException('Jeton CSRF invalide.');
            }

            try {
                $this->subscriptionService->createOrRenewSubscription($actor, $request->request->all());
                $this->addFlash('success', sprintf('La licence de %s a été renouvelée avec succès.', $current->getAgency()?->getName()));

                return $this->redirectToRoute('admin_platform_subscription_index');
            } catch (\Throwable $e) {
                $this->addFlash('error', $e->getMessage());
            }
        }

        $now = new \DateTimeImmutable();
        $baseEnd = $current->getEndAt() ?? $now;
        $suggestedStart = $baseEnd > $now ? $baseEnd : $now;
        $days = (int) ($current->getPlan()?->getDurationDays() ?? 30);

        return $this->render('admin/platform/subscription/add.html.twig', [
            'page'            => 'subscription',
            'is_renewal'      => true,
            'sub'             => [
                'id'          => $current->getId(),
                'agency_id'   => $current->getAgency()?->getId(),
                'agency_name' => $current->getAgency()?->getName(),
                'country'     => $current->getAgency()?->getCountry(),
                'plan_id'     => $current->getPlan()?->getId(),
                'price'       => (float) ($current->getPlan()?->getPrice() ?? 0),
            ],
            'suggested_start' => $suggestedStart,
            'suggested_end'   => $suggestedStart->modify(sprintf('+%d days', $days)),
        ] + $this->subscriptionService->getFormOptions());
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

        $payment = $this->em->getRepository(\App\Entity\SubscriptionPayment::class)->findOneBy([
            'invoice' => $invoice,
        ]);

        $logoPath = $this->getParameter('kernel.project_dir') . '/public/img-core/logo.png';
        $logoBase64 = is_file($logoPath)
            ? 'data:image/png;base64,' . base64_encode((string) file_get_contents($logoPath))
            : null;

        $html = $this->renderView('admin/platform/agency/invoice_receipt_pdf.html.twig', [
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
