<?php

declare(strict_types=1);

namespace App\Controller\web\admin\platform;

use App\Controller\web\admin\AbstractAdminController;
use App\Dto\admin\platform\PlatformDiscountFormData;
use App\Entity\InvoicePlatformDiscount;
use App\Entity\PlatformDiscount;
use App\Enum\FeeType;
use App\Enum\PlatformDiscountStatus;
use App\Enum\Scope;
use App\Form\platform\PlatformDiscountFormType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class DiscountController extends AbstractAdminController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {}

    protected function scope(): Scope
    {
        return Scope::Platform;
    }

    #[Route('/admin/platform/discounts', name: 'admin_platform_discount_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyAccessUnlessGranted('plan.view');
        $this->actor();

        $activeTab = (string) $request->query->get('tab', 'campaigns');

        // 1. Onglet 1 : Filtre Campagnes (Top 25)
        $campFilterForm = $this->createFormBuilder(null, ['method' => 'GET', 'csrf_protection' => false])
            ->add('campaign', \App\Form\platform\PlatformDiscountAutocompleteField::class, [
                'label'    => 'Rechercher une campagne',
                'required' => false,
            ])
            ->getForm();
        $campFilterForm->handleRequest($request);

        /** @var PlatformDiscount|null $selectedCampaign */
        $selectedCampaign = $campFilterForm->get('campaign')->getData();
        $campaignStatus = trim((string) $request->query->get('status', ''));
        $hasCampaignFilters = null !== $selectedCampaign || '' !== $campaignStatus;

        $campQb = $this->em->createQueryBuilder()
            ->select('d', 'c')
            ->from(PlatformDiscount::class, 'd')
            ->leftJoin('d.currency', 'c')
            ->orderBy('d.id', 'DESC')
            ->setMaxResults(25);

        if (null !== $selectedCampaign) {
            $campQb->andWhere('d = :camp')->setParameter('camp', $selectedCampaign);
        }
        if ('' !== $campaignStatus && null !== ($enumStatus = PlatformDiscountStatus::tryFrom($campaignStatus))) {
            $campQb->andWhere('d.status = :st')->setParameter('st', $enumStatus);
        }

        /** @var list<PlatformDiscount> $discounts */
        $discounts = $campQb->getQuery()->getResult();
        $platformDiscounts = [];
        foreach ($discounts as $d) {
            $platformDiscounts[] = [
                'id'         => (int) $d->getId(),
                'name'       => (string) $d->getName(),
                'type'       => $d->getType()->value,
                'value'      => (float) $d->getValue(),
                'currency'   => $d->getCurrency()?->getCode(),
                'validFrom'  => $d->getValidFrom(),
                'validUntil' => $d->getValidUntil(),
                'maxUses'    => $d->getMaxUses(),
                'usedCount'  => $d->getUsedCount(),
                'status'     => $d->getStatus()->value,
            ];
        }

        // 2. Onglet 2 : Filtre Agences Bénéficiaires (Top 25)
        $filterForm = $this->createFormBuilder(null, ['method' => 'GET', 'csrf_protection' => false])
            ->add('discount', \App\Form\platform\PlatformDiscountAutocompleteField::class, [
                'label'    => 'Campagne Promotionnelle',
                'required' => false,
            ])
            ->getForm();
        $filterForm->handleRequest($request);

        /** @var PlatformDiscount|null $selectedDiscount */
        $selectedDiscount = $filterForm->get('discount')->getData();
        $filterDateFrom = trim((string) $request->query->get('date_from', ''));
        $filterDateTo = trim((string) $request->query->get('date_to', ''));
        $hasBeneficiaryFilters = null !== $selectedDiscount || '' !== $filterDateFrom || '' !== $filterDateTo;

        $usageQb = $this->em->createQueryBuilder()
            ->select('ipd', 'd', 'inv', 'ag', 'cur')
            ->from(InvoicePlatformDiscount::class, 'ipd')
            ->join('ipd.platformDiscount', 'd')
            ->join('ipd.invoice', 'inv')
            ->join('inv.agency', 'ag')
            ->join('ipd.currency', 'cur')
            ->orderBy('ipd.id', 'DESC')
            ->setMaxResults(25);

        if (null !== $selectedDiscount) {
            $usageQb->andWhere('d = :disc')->setParameter('disc', $selectedDiscount);
        }
        if ('' !== $filterDateFrom) {
            $usageQb->andWhere('inv.issuedAt >= :dFrom')->setParameter('dFrom', new \DateTimeImmutable($filterDateFrom . ' 00:00:00'));
        }
        if ('' !== $filterDateTo) {
            $usageQb->andWhere('inv.issuedAt <= :dTo')->setParameter('dTo', new \DateTimeImmutable($filterDateTo . ' 23:59:59'));
        }

        /** @var list<InvoicePlatformDiscount> $usages */
        $usages = $usageQb->getQuery()->getResult();

        $discountUsages = [];
        foreach ($usages as $u) {
            $discountUsages[] = [
                'id'            => (int) $u->getId(),
                'discount_name' => (string) $u->getPlatformDiscount()?->getName(),
                'agency_name'   => (string) $u->getInvoice()?->getAgency()?->getName(),
                'agency_code'   => (string) $u->getInvoice()?->getAgency()?->getCode(),
                'invoiceNumber' => (string) $u->getInvoice()?->getInvoiceNumber(),
                'amount'        => (float) $u->getAmount(),
                'currency'      => (string) $u->getCurrency()?->getCode(),
                'appliedAt'     => $u->getInvoice()?->getIssuedAt(),
            ];
        }

        return $this->render('admin/platform/discount/index.html.twig', [
            'page'               => 'discount',
            'active_tab'         => $hasBeneficiaryFilters ? 'beneficiaries' : $activeTab,
            'platform_discounts' => $platformDiscounts,
            'discount_usages'    => $discountUsages,
            'camp_filter_form'   => $campFilterForm->createView(),
            'filter_form'        => $filterForm->createView(),
            'campaign_filters'   => [
                'has_active' => $hasCampaignFilters,
                'status'     => $campaignStatus,
            ],
            'usage_filters'      => [
                'has_active' => $hasBeneficiaryFilters,
                'date_from'  => $filterDateFrom,
                'date_to'    => $filterDateTo,
            ],
        ]);
    }



    #[Route('/admin/platform/discounts/add', name: 'admin_platform_discount_add', methods: ['GET', 'POST'])]
    public function add(Request $request): Response
    {
        $this->denyAccessUnlessGranted('plan.write');
        $actor = $this->actor();

        $now = new \DateTimeImmutable();
        $dto = new PlatformDiscountFormData();
        $dto->validFrom = $now;
        $dto->validUntil = $now->modify('+6 months');

        $form = $this->createForm(PlatformDiscountFormType::class, $dto);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $discount = (new PlatformDiscount())
                ->setName((string) $dto->name)
                ->setType($dto->type)
                ->setValue(number_format((float) $dto->value, 4, '.', ''))
                ->setCurrency(FeeType::Fixed === $dto->type ? $dto->currency : null)
                ->setValidFrom($dto->validFrom->setTime(0, 0, 0))
                ->setValidUntil($dto->validUntil?->setTime(23, 59, 59))
                ->setMaxUses($dto->maxUses)
                ->setStatus($dto->isActive ? PlatformDiscountStatus::Active : PlatformDiscountStatus::Cancelled)
                ->setCreatedBy($actor);

            $this->em->persist($discount);
            $this->em->flush();
            $this->enforceSingleActiveDiscount($discount);

            $this->addFlash('success', sprintf('La campagne promotionnelle [%s] a été créée.', $discount->getName()));
            return $this->redirectToRoute('admin_platform_discount_index');
        }

        return $this->render('admin/platform/discount/form.html.twig', [
            'page'    => 'discount',
            'is_edit' => false,
            'form'    => $form->createView(),
        ]);
    }

    #[Route('/admin/platform/discounts/{id}/edit', name: 'admin_platform_discount_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted('plan.write');
        $this->actor();

        $discount = $this->em->getRepository(PlatformDiscount::class)->find($id);
        if (!$discount instanceof PlatformDiscount) {
            throw $this->createNotFoundException('Campagne promotionnelle introuvable.');
        }

        $dto = new PlatformDiscountFormData();
        $dto->name = $discount->getName();
        $dto->type = $discount->getType();
        $dto->value = (float) $discount->getValue();
        $dto->currency = $discount->getCurrency();
        $dto->validFrom = $discount->getValidFrom();
        $dto->validUntil = $discount->getValidUntil();
        $dto->maxUses = $discount->getMaxUses();
        $dto->isActive = PlatformDiscountStatus::Active === $discount->getStatus();

        $form = $this->createForm(PlatformDiscountFormType::class, $dto);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $discount
                ->setName((string) $dto->name)
                ->setType($dto->type)
                ->setValue(number_format((float) $dto->value, 4, '.', ''))
                ->setCurrency(FeeType::Fixed === $dto->type ? $dto->currency : null)
                ->setValidFrom($dto->validFrom->setTime(0, 0, 0))
                ->setValidUntil($dto->validUntil?->setTime(23, 59, 59))
                ->setMaxUses($dto->maxUses)
                ->setStatus($dto->isActive ? PlatformDiscountStatus::Active : PlatformDiscountStatus::Cancelled);

            $this->em->flush();
            $this->enforceSingleActiveDiscount($discount);

            $this->addFlash('success', sprintf('La campagne [%s] a été mise à jour.', $discount->getName()));
            return $this->redirectToRoute('admin_platform_discount_index');
        }

        return $this->render('admin/platform/discount/form.html.twig', [
            'page'     => 'discount',
            'is_edit'  => true,
            'discount' => $discount,
            'form'     => $form->createView(),
        ]);
    }

    #[Route('/admin/platform/discounts/{id}/toggle', name: 'admin_platform_discount_toggle', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function toggle(int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted('plan.write');
        $this->actor();

        if (!$this->isCsrfTokenValid('toggle_discount_' . $id, (string) $request->request->get('_token'))) {
            throw new BadRequestHttpException('Jeton CSRF invalide.');
        }

        $discount = $this->em->getRepository(PlatformDiscount::class)->find($id);
        if (!$discount instanceof PlatformDiscount) {
            throw $this->createNotFoundException('Campagne promotionnelle introuvable.');
        }

        $newStatus = PlatformDiscountStatus::Active === $discount->getStatus()
            ? PlatformDiscountStatus::Cancelled
            : PlatformDiscountStatus::Active;

        $discount->setStatus($newStatus);
        $this->em->flush();
        $this->enforceSingleActiveDiscount($discount);

        $this->addFlash('success', sprintf('Statut de la remise [%s] modifié.', $discount->getName()));
        return $this->redirectToRoute('admin_platform_discount_index');
    }

    private function enforceSingleActiveDiscount(PlatformDiscount $activeDiscount): void
    {
        if (PlatformDiscountStatus::Active !== $activeDiscount->getStatus()) {
            return;
        }
        $others = $this->em->getRepository(PlatformDiscount::class)->findBy([
            'status' => PlatformDiscountStatus::Active,
        ]);
        foreach ($others as $other) {
            if ($other->getId() !== $activeDiscount->getId()) {
                $other->setStatus(PlatformDiscountStatus::Cancelled);
            }
        }
        $this->em->flush();
    }
}
