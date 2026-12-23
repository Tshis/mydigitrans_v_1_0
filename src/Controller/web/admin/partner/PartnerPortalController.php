<?php

declare(strict_types=1);

namespace App\Controller\web\admin\partner;

use App\Entity\User;
use App\Enum\UserType;
use App\Service\PartnerPortalService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class PartnerPortalController extends AbstractController
{
    public function __construct(
        private readonly PartnerPortalService $portalService,
        private readonly EntityManagerInterface $em,
    ) {}

    #[Route('/admin/partner/dashboard', name: 'admin_partner_dashboard_index', methods: ['GET'])]
    public function index(): Response
    {
        $partner = $this->requirePartner();

        return $this->render('admin/partner/dashboard.html.twig', [
            'page' => 'dashboard',
        ] + $this->portalService->buildDashboard($partner));
    }

    #[Route('/admin/partner/my-network', name: 'admin_partner_network_index', methods: ['GET'])]
    public function myNetwork(Request $request): Response
    {
        $partner = $this->requirePartner();

        $filters = [
            'search' => trim((string) $request->query->get('search', '')),
            'type'   => trim((string) $request->query->get('type', '')),
            'level'  => trim((string) $request->query->get('level', '')),
        ];
        $hasActive = '' !== $filters['search'] || '' !== $filters['type'] || '' !== $filters['level'];

        return $this->render('admin/partner/network.html.twig', [
            'page'            => 'network',
            'affiliates_list' => $this->portalService->buildNetwork($partner, $filters),
            'filters'         => $filters + ['has_active' => $hasActive],
        ]);
    }

    #[Route('/admin/partner/my-withdrawals', name: 'admin_partner_withdrawal_index', methods: ['GET'])]
    public function myWithdrawals(Request $request): Response
    {
        $partner = $this->requirePartner();


        $filters = [
            'status' => trim((string) $request->query->get('status', '')),
            'from'   => trim((string) $request->query->get('from', '')),
            'to'     => trim((string) $request->query->get('to', '')),
        ];
        $hasActive = '' !== $filters['status'] || '' !== $filters['from'] || '' !== $filters['to'];

        $withdrawalData = $this->portalService->buildWithdrawals($partner, $filters);

        return $this->render('admin/partner/withdrawal.html.twig', [
            'page'             => 'withdrawal',
            'summary' => $withdrawalData,
            'payments_history' => $withdrawalData['rows'],
            'filters'          => $filters + ['has_active' => $hasActive],
        ]);
    }


    #[Route('/admin/partner/my-withdrawals/{id}/acknowledge', name: 'admin_partner_withdrawal_acknowledge', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function acknowledgePayment(int $id, Request $request): Response
    {
        $partner = $this->requirePartner();

        if (!$this->isCsrfTokenValid('ack_payment_' . $id, (string) $request->request->get('_token'))) {
            throw new BadRequestHttpException('Jeton CSRF invalide.');
        }

        try {
            $this->portalService->acknowledgePayment($partner, $id);
            $this->addFlash('success', 'Votre accusé de réception a été scellé. La transaction est officiellement clôturée.');
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('admin_partner_withdrawal_index');
    }

    private function requirePartner(): User
    {
        $this->denyAccessUnlessGranted('IS_AUTHENTICATED_FULLY');

        $sessionUser = $this->getUser();
        $user = ($sessionUser instanceof User && null !== $sessionUser->getId())
            ? ($this->em->find(User::class, (int) $sessionUser->getId()) ?? $sessionUser)
            : $sessionUser;

        if (!$user instanceof User || UserType::Partner !== $user->getUserType()) {
            throw $this->createAccessDeniedException('Cet espace est réservé aux partenaires apporteurs d\'affaires.');
        }

        return $user;
    }
}
