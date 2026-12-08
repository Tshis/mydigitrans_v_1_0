<?php

declare(strict_types=1);

namespace App\Controller\web\admin\platform;

use App\Controller\web\admin\AbstractAdminController;
use App\Entity\Agency;
use App\Entity\Currency;
use App\Entity\SubscriptionPlan;
use App\Enum\Scope;
use App\Exception\AgencyRegistrationException;
use App\Form\platform\PlatformAgencyCreateType;
use App\Form\platform\PlatformAgencyEditType;
use App\Service\PlatformAgencyService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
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

        $dto = new \App\Dto\admin\platform\PlatformAgencyCreateData();
        $dto->expiredAt = (new \DateTimeImmutable())->modify('+30 days');
        $dto->baseCurrency = $this->em->getRepository(Currency::class)->findOneBy(['code' => 'CDF']);

        $form = $this->createForm(PlatformAgencyCreateType::class, $dto);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $agency = $this->agencyService->createAgencyFromDto($actor, $dto);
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
            'page' => 'agency',
            'form' => $form->createView(),
        ]);
    }

    #[Route('/admin/platform/agencies/{code}/edit', name: 'admin_platform_agency_edit', methods: ['GET', 'POST'])]
    public function edit(string $code, Request $request): Response
    {
        $this->denyAccessUnlessGranted('agency.write');
        $actor = $this->actor();
        $agency = $this->requireAgency($code);
        $profile = $this->agencyService->getAgencyProfile($agency);

        $dto = new \App\Dto\admin\platform\PlatformAgencyEditData();
        $dto->name = $agency->getName();
        $dto->email = $agency->getEmail();
        $dto->phone = $agency->getPhone();
        $dto->address = $agency->getAddress();
        $dto->registrationNumber = $agency->getRegistrationNumber();
        $dto->taxNumber = $agency->getTaxNumber();
        $dto->isVerified = $agency->isVerified();
        $dto->isActive = $agency->isActive();
        $dto->expiredAt = $profile['agency']['expired_at'];
        if (!empty($profile['agency']['plan_id'])) {
            $dto->plan = $this->em->getRepository(SubscriptionPlan::class)->find((int) $profile['agency']['plan_id']);
        }

        $form = $this->createForm(PlatformAgencyEditType::class, $dto);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $this->agencyService->updateAgencyFromDto($actor, $agency, $dto);
                $this->addFlash('success', sprintf('La fiche et la licence de [%s] ont été mises à jour.', $agency->getName()));

                return $this->redirectToRoute('admin_platform_agency_show', ['code' => $agency->getCode()]);
            } catch (\Throwable $e) {
                $this->addFlash('error', $e->getMessage());
            }
        }

        return $this->render('admin/platform/agency/edit.html.twig', [
            'page'   => 'agency',
            'agency' => $profile['agency'],
            'form'   => $form->createView(),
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



    #[Route('/admin/platform/agencies/{code}/invoices', name: 'admin_platform_agency_invoices', methods: ['GET'])]
    public function invoices(string $code, Request $request): Response
    {
        $this->denyAccessUnlessGranted('invoice.view');
        $this->actor();
        $agency = $this->requireAgency($code);

        $from = $request->query->get('from');
        $referer = (string) $request->headers->get('referer', '');

        $backUrl = match (true) {
            $from === 'subscriptions' || str_contains($referer, '/admin/platform/subscriptions') => $this->generateUrl('admin_platform_subscription_index'),
            $from === 'invoices' || str_contains($referer, '/admin/platform/invoices')           => $this->generateUrl('admin_platform_invoice_index'),
            default                                                                              => $this->generateUrl('admin_platform_agency_show', ['code' => $agency->getCode()]),
        };

        return $this->render('admin/platform/agency/invoices.html.twig', [
            'page'          => 'agency',
            'agency'        => [
                'id'   => $agency->getId(),
                'code' => $agency->getCode(),
                'name' => $agency->getName(),
            ],
            'back_url'      => $backUrl,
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
