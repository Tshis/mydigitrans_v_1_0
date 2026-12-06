<?php

declare(strict_types=1);

namespace App\Controller\web\admin\platform;

use App\Controller\web\admin\AbstractAdminController;
use App\Entity\Agency;
use App\Entity\Currency;
use App\Entity\SubscriptionPlan;
use App\Enum\ActiveStatus;
use App\Enum\Scope;
use App\Exception\AgencyRegistrationException;
use App\Service\PlatformAgencyService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class AgencyController extends AbstractAdminController
{
    public function __construct(
        private readonly PlatformAgencyService $agencyService,
        private readonly EntityManagerInterface $em,
    ) {}

    protected function scope(): Scope
    {
        return Scope::Platform;
    }

    #[Route('/admin/platform/agencies', name: 'admin_platform_agency_index', methods: ['GET'])]
    public function index(): Response
    {
        $this->denyAccessUnlessGranted('agency.view');
        $this->actor();

        return $this->render('admin/platform/agency/index.html.twig', [
            'page' => 'agency',
        ] + $this->agencyService->getPortfolioOverview());
    }

    #[Route('/admin/platform/agency/add', name: 'admin_platform_agency_add', methods: ['GET', 'POST'])]
    public function add(Request $request): Response
    {
        $this->denyAccessUnlessGranted('agency.write');
        $actor = $this->actor();

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('platform_agency_add', (string) $request->request->get('_token'))) {
                throw new BadRequestHttpException('Jeton CSRF invalide.');
            }

            try {
                $agency = $this->agencyService->createAgencyByPlatform($actor, $request->request->all());
                $this->addFlash('success', sprintf(
                    'L\'agence [%s] (%s) a été créée avec son siège, son administrateur et son forfait.',
                    $agency->getName(),
                    $agency->getCode()
                ));

                return $this->redirectToRoute('admin_platform_agency_show', ['code' => $agency->getCode()]);
            } catch (AgencyRegistrationException $e) {
                foreach ($e->getErrors() as $msg) {
                    $this->addFlash('error', $msg);
                }
            } catch (\Throwable $e) {
                $this->addFlash('error', $e->getMessage());
            }
        }

        return $this->render('admin/platform/agency/add.html.twig', [
            'page'       => 'agency',
            'plans'      => $this->em->getRepository(SubscriptionPlan::class)->findBy(['status' => ActiveStatus::Active], ['price' => 'ASC']),
            'currencies' => $this->em->getRepository(Currency::class)->findBy([], ['code' => 'ASC']),
        ]);
    }

    #[Route('/admin/platform/agencies/{code}', name: 'admin_platform_agency_show', methods: ['GET'])]
    public function show(string $code): Response
    {
        $this->denyAccessUnlessGranted('agency.view');
        $this->actor();

        $agency = $this->requireAgency($code);

        return $this->render('admin/platform/agency/show.html.twig', [
            'page' => 'agency',
        ] + $this->agencyService->getAgencyProfile($agency));
    }

    #[Route('/admin/platform/agencies/{code}/edit', name: 'admin_platform_agency_edit', methods: ['GET', 'POST'])]
    public function edit(string $code, Request $request): Response
    {
        $this->denyAccessUnlessGranted('agency.write');
        $actor = $this->actor();
        $agency = $this->requireAgency($code);

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('platform_agency_edit_' . $agency->getCode(), (string) $request->request->get('_token'))) {
                throw new BadRequestHttpException('Jeton CSRF invalide.');
            }

            try {
                $this->agencyService->updateAgency($actor, $agency, $request->request->all());
                $this->addFlash('success', sprintf('La fiche et la licence de [%s] ont été mises à jour.', $agency->getName()));

                return $this->redirectToRoute('admin_platform_agency_show', ['code' => $agency->getCode()]);
            } catch (\Throwable $e) {
                $this->addFlash('error', $e->getMessage());
            }
        }

        return $this->render('admin/platform/agency/edit.html.twig', [
            'page' => 'agency',
        ] + $this->agencyService->getAgencyProfile($agency));
    }

    #[Route('/admin/platform/agencies/{code}/invoices', name: 'admin_platform_agency_invoices', methods: ['GET'])]
    public function invoices(string $code): Response
    {
        $this->denyAccessUnlessGranted('invoice.view');
        $this->actor();
        $agency = $this->requireAgency($code);

        return $this->render('admin/platform/agency/invoices.html.twig', [
            'page'          => 'agency',
            'agency'        => [
                'id'   => $agency->getId(),
                'code' => $agency->getCode(),
                'name' => $agency->getName(),
            ],
            'invoices_list' => $this->agencyService->getAgencyInvoices($agency),
        ]);
    }

    private function requireAgency(string $code): Agency
    {
        $agency = $this->em->getRepository(Agency::class)->findOneBy(['code' => $code]);
        if (!$agency instanceof Agency) {
            throw $this->createNotFoundException('Compagnie d\'agence introuvable.');
        }

        return $agency;
    }
}
