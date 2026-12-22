<?php

declare(strict_types=1);

namespace App\Controller\web\admin\platform;

use App\Controller\web\admin\AbstractAdminController;
use App\Dto\admin\platform\PartnerFormData;
use App\Entity\User;
use App\Enum\Scope;
use App\Enum\UserType;
use App\Form\platform\PartnerFormType;
use App\Form\platform\PartnerSponsorAutocompleteField;
use App\Service\PlatformPartnerService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class PartnerController extends AbstractAdminController
{
    public function __construct(
        private readonly PlatformPartnerService $partnerService,
        private readonly EntityManagerInterface $em,
    ) {}

    protected function scope(): Scope
    {
        return Scope::Platform;
    }

    #[Route('/admin/platform/partners', name: 'admin_platform_partner_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyAccessUnlessGranted('commission.view');
        $this->actor();

        $filterForm = $this->createFormBuilder(null, ['method' => 'GET', 'csrf_protection' => false])
            ->add('parent', PartnerSponsorAutocompleteField::class, [
                'label'    => 'Sponsor Direct (Parrain)',
                'required' => false,
            ])
            ->getForm();
        $filterForm->handleRequest($request);

        /** @var User|null $selectedParent */
        $selectedParent = $filterForm->get('parent')->getData();

        $filters = [
            'search' => trim((string) $request->query->get('search', '')),
            'parent' => $selectedParent,
            'status' => trim((string) $request->query->get('status', '')),
        ];

        $hasActive = '' !== $filters['search'] || null !== $selectedParent || '' !== $filters['status'];

        return $this->render('admin/platform/partner/index.html.twig', [
            'page'          => 'partner',
            'partners_list' => $this->partnerService->listPartners($filters),
            'filter_form'   => $filterForm->createView(),
            'filters'       => [
                'search'     => $filters['search'],
                'status'     => $filters['status'],
                'has_active' => $hasActive,
            ],
        ]);
    }

    #[Route('/admin/platform/partners/add', name: 'admin_platform_partner_add', methods: ['GET', 'POST'])]
    public function add(Request $request): Response
    {
        $this->denyAccessUnlessGranted('commission.write');
        $this->actor();

        $dto = new PartnerFormData();
        $form = $this->createForm(PartnerFormType::class, $dto, ['is_edit' => false]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $partner = $this->partnerService->createPartner($dto);
                $this->addFlash('success', sprintf(
                    'Le partenaire %s a été enrôlé (Code parrainage : %s).',
                    $partner->getFullName(),
                    $partner->getReferralToken()
                ));

                return $this->redirectToRoute('admin_platform_partner_index');
            } catch (\DomainException $e) {
                $this->addFlash('error', $e->getMessage());
            }
        }

        return $this->render('admin/platform/partner/form.html.twig', [
            'page'    => 'partner',
            'is_edit' => false,
            'form'    => $form->createView(),
        ]);
    }

    #[Route('/admin/platform/partners/{id}/edit', name: 'admin_platform_partner_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted('commission.write');
        $this->actor();

        $partner = $this->requirePartner($id);

        $dto = new PartnerFormData();
        $dto->parent = $partner->getParent();
        $dto->firstname = $partner->getFirstname();
        $dto->lastname = $partner->getLastname();
        $dto->email = $partner->getEmail();
        $dto->phone = $partner->getPhone();
        $dto->isActive = $partner->isActive();

        $form = $this->createForm(PartnerFormType::class, $dto, ['is_edit' => true]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $this->partnerService->updatePartner($partner, $dto);
                $this->addFlash('success', sprintf('Les informations de %s ont été mises à jour.', $partner->getFullName()));

                return $this->redirectToRoute('admin_platform_partner_index');
            } catch (\DomainException $e) {
                $this->addFlash('error', $e->getMessage());
            }
        }

        return $this->render('admin/platform/partner/form.html.twig', [
            'page'    => 'partner',
            'is_edit' => true,
            'partner' => $partner,
            'form'    => $form->createView(),
        ]);
    }

    #[Route('/admin/platform/partners/{id}/details', name: 'admin_platform_partner_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(int $id): Response
    {
        $this->denyAccessUnlessGranted('commission.view');
        $this->actor();

        $partner = $this->requirePartner($id);

        return $this->render('admin/platform/partner/show.html.twig', [
            'page' => 'partner',
        ] + $this->partnerService->getPartnerDetail($partner));
    }

    #[Route('/admin/platform/partners/{id}/toggle', name: 'admin_platform_partner_toggle', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function toggleStatus(int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted('commission.write');
        $this->actor();

        if (!$this->isCsrfTokenValid('toggle_partner_' . $id, (string) $request->request->get('_token'))) {
            throw new BadRequestHttpException('Jeton CSRF invalide.');
        }

        $partner = $this->requirePartner($id);
        $partner->setIsActive(!$partner->isActive());
        $this->em->flush();

        $this->addFlash('success', sprintf(
            'Le compte partenaire de %s est désormais %s.',
            $partner->getFullName(),
            $partner->isActive() ? 'actif' : 'suspendu'
        ));

        return $this->redirectToRoute('admin_platform_partner_index');
    }

    private function requirePartner(int $id): User
    {
        $partner = $this->em->getRepository(User::class)->find($id);
        if (!$partner instanceof User || UserType::Partner !== $partner->getUserType()) {
            throw $this->createNotFoundException('Partenaire apporteur d\'affaires introuvable.');
        }

        return $partner;
    }
}
