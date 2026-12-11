<?php

declare(strict_types=1);

namespace App\Controller\web\admin\platform;

use App\Controller\web\admin\AbstractAdminController;
use App\Dto\admin\platform\FeatureFormData;
use App\Dto\admin\platform\SubscriptionPlanFormData;
use App\Entity\Feature;
use App\Entity\PlanFeature;
use App\Entity\SubscriptionPlan;
use App\Entity\User;
use App\Enum\ActiveStatus;
use App\Enum\Scope;
use App\Form\platform\FeatureFormType;
use App\Form\platform\SubscriptionPlanAutocompleteField;
use App\Form\platform\SubscriptionPlanFormType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class SubscriptionPlanController extends AbstractAdminController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {}

    protected function scope(): Scope
    {
        return Scope::Platform;
    }


    #[Route('/admin/platform/subscription-plans', name: 'admin_platform_plan_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyAccessUnlessGranted('plan.view');
        $this->actor();

        $activeTab = (string) $request->query->get('tab', 'plans');

        // 1. Onglet 1 : Filtre UX Autocomplete + Statut des Forfaits
        $planFilterForm = $this->createFormBuilder(null, ['method' => 'GET', 'csrf_protection' => false])
            ->add('plan', SubscriptionPlanAutocompleteField::class, [
                'label'    => 'Cibler un Forfait',
                'required' => false,
            ])
            ->getForm();
        $planFilterForm->handleRequest($request);

        /** @var SubscriptionPlan|null $selectedPlan */
        $selectedPlan = $planFilterForm->get('plan')->getData();
        // Par défaut à l'index, on n'affiche que les forfaits actifs
        $statusFilter = trim((string) $request->query->get('status', 'active'));
        $hasPlanFilters = null !== $selectedPlan || 'active' !== $statusFilter;

        $qb = $this->em->createQueryBuilder()
            ->select('p', 'c', 'pf', 'f')
            ->from(SubscriptionPlan::class, 'p')
            ->join('p.currency', 'c')
            ->leftJoin('p.planFeatures', 'pf')
            ->leftJoin('pf.feature', 'f')
            ->orderBy('p.price', 'ASC');

        if (null !== $selectedPlan) {
            $qb->andWhere('p = :selectedPlan')->setParameter('selectedPlan', $selectedPlan);
        } elseif ('active' === $statusFilter) {
            $qb->andWhere('p.status = :st')->setParameter('st', ActiveStatus::Active);
        } elseif ('inactive' === $statusFilter) {
            $qb->andWhere('p.status = :st')->setParameter('st', ActiveStatus::Inactive);
        }


        /** @var list<SubscriptionPlan> $plans */
        $plans = $qb->getQuery()->getResult();

        /** @var list<array{planId: int, subCount: string}> $usageRows */
        $usageRows = $this->em->createQueryBuilder()
            ->select('IDENTITY(s.plan) AS planId', 'COUNT(s.id) AS subCount')
            ->from(\App\Entity\Subscription::class, 's')
            ->groupBy('s.plan')
            ->getQuery()
            ->getResult();

        $usageByPlanId = [];
        foreach ($usageRows as $row) {
            $usageByPlanId[(int) $row['planId']] = (int) $row['subCount'];
        }

        $plansList = [];
        foreach ($plans as $plan) {
            $featuresMap = [];
            foreach ($plan->getPlanFeatures() as $pf) {
                $feat = $pf->getFeature();
                if (null !== $feat && ActiveStatus::Active === $feat->getStatus()) {
                    $featuresMap[$feat->getCode()] = $feat->getName();
                }
            }

            $planId = (int) $plan->getId();
            $plansList[] = [
                'id'            => $planId,
                'name'          => (string) $plan->getName(),
                'price'         => (float) $plan->getPrice(),
                'currency'      => (string) $plan->getCurrency()?->getCode(),
                'duration_days' => $plan->getDurationDays(),
                'max_branches'  => $plan->getMaxBranches() ?? 'Illimité',
                'max_buses'     => $plan->getMaxBuses() ?? 'Illimité',
                'max_users'     => $plan->getMaxUsers() ?? 'Illimité',
                'promo_days'    => $plan->getPromoTrialDays(),
                'promo_max'     => $plan->getPromoMaxAgencies(),
                'status'        => $plan->getStatus()->value,
                'sub_count'     => $usageByPlanId[$planId] ?? 0,
                'features'      => $featuresMap,
            ];
        }

        // 2. Onglet 2 : Stats KPI des Fonctionnalités + Filtre UX Autocomplete (Actives par défaut)
        $activeFeaturesCount = (int) $this->em->getRepository(Feature::class)->count(['status' => ActiveStatus::Active]);
        $inactiveFeaturesCount = (int) $this->em->getRepository(Feature::class)->count(['status' => ActiveStatus::Inactive]);
        $totalFeaturesCount = $activeFeaturesCount + $inactiveFeaturesCount;

        $featureFilterForm = $this->createFormBuilder(null, ['method' => 'GET', 'csrf_protection' => false])
            ->add('feature', \App\Form\platform\FeatureAutocompleteField::class, [
                'label'    => 'Rechercher une Fonctionnalité',
                'required' => false,
            ])
            ->getForm();
        $featureFilterForm->handleRequest($request);

        /** @var Feature|null $selectedFeature */
        $selectedFeature = $featureFilterForm->get('feature')->getData();
        // Par défaut à l'index, on n'affiche que les fonctionnalités actives
        $featureStatusFilter = trim((string) $request->query->get('f_status', 'active'));
        $hasFeatureFilters = null !== $selectedFeature || 'active' !== $featureStatusFilter;

        $featQb = $this->em->createQueryBuilder()
            ->select('f')
            ->from(Feature::class, 'f')
            ->orderBy('f.name', 'ASC');

        if (null !== $selectedFeature) {
            $featQb->andWhere('f = :selFeat')->setParameter('selFeat', $selectedFeature);
        } elseif ('active' === $featureStatusFilter) {
            $featQb->andWhere('f.status = :fSt')->setParameter('fSt', ActiveStatus::Active);
        } elseif ('inactive' === $featureStatusFilter) {
            $featQb->andWhere('f.status = :fSt')->setParameter('fSt', ActiveStatus::Inactive);
        }

        /** @var list<Feature> $features */
        $features = $featQb->getQuery()->getResult();
        $systemFeatures = [];
        foreach ($features as $feat) {
            $systemFeatures[] = [
                'id'          => (int) $feat->getId(),
                'code'        => (string) $feat->getCode(),
                'name'        => (string) $feat->getName(),
                'description' => (string) ($feat->getDescription() ?? ''),
                'createdAt'   => $feat->getCreatedAt(),
                'status'      => $feat->getStatus()->value,
            ];
        }

        $activePlansCount = (int) $this->em->getRepository(SubscriptionPlan::class)->count(['status' => ActiveStatus::Active]);
        $totalPlansCount = (int) $this->em->getRepository(SubscriptionPlan::class)->count([]);

        return $this->render('admin/platform/subscription_plan/index.html.twig', [
            'page'                => 'plan',
            'active_tab'          => $hasFeatureFilters ? 'features' : $activeTab,
            'plans_list'          => $plansList,
            'plan_filter_form'    => $planFilterForm->createView(),
            'plan_stats'          => [
                'total'  => $totalPlansCount,
                'active' => $activePlansCount,
            ],
            'plan_filters'        => [
                'has_active' => $hasPlanFilters,
                'status'     => $statusFilter,
            ],
            'system_features'     => $systemFeatures,
            'feature_filter_form' => $featureFilterForm->createView(),
            'feature_filters'     => [
                'has_active' => $hasFeatureFilters,
                'status'     => $featureStatusFilter,
            ],
            'feature_stats'       => [
                'total'    => $totalFeaturesCount,
                'active'   => $activeFeaturesCount,
                'inactive' => $inactiveFeaturesCount,
            ],
        ]);
    } //index



    #[Route('/admin/platform/subscription-plans/add', name: 'admin_platform_plan_add', methods: ['GET', 'POST'])]
    public function addPlan(Request $request): Response
    {
        $this->denyAccessUnlessGranted('plan.write');
        $actor = $this->actor();

        $dto = new SubscriptionPlanFormData();
        $form = $this->createForm(SubscriptionPlanFormType::class, $dto, ['is_edit' => false]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $plan = new SubscriptionPlan();
            $plan->setCreatedBy($actor);
            $this->syncPlanFromDto($plan, $dto, $actor);

            $this->addFlash('success', sprintf('Le forfait [%s] a été créé et publié.', $plan->getName()));
            return $this->redirectToRoute('admin_platform_plan_index', ['tab' => 'features']);
        }

        return $this->render('admin/platform/subscription_plan/form.html.twig', [
            'page'          => 'plan',
            'is_edit'         => false,
            'form'            => $form->createView(),
            'system_features' => $this->em->getRepository(Feature::class)->findBy(['status' => ActiveStatus::Active], ['name' => 'ASC']),
        ]);
    } //addPlan

    #[Route('/admin/platform/subscription-plans/{id}/edit', name: 'admin_platform_plan_edit', methods: ['GET', 'POST'])]
    public function editPlan(int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted('plan.write');
        $actor = $this->actor();

        $plan = $this->em->getRepository(SubscriptionPlan::class)->find($id);
        if (!$plan instanceof SubscriptionPlan) {
            throw $this->createNotFoundException('Forfait introuvable.');
        }

        $dto = new SubscriptionPlanFormData();
        $dto->name = $plan->getName();
        $dto->price = (float) $plan->getPrice();
        $dto->currency = $plan->getCurrency();
        $dto->durationDays = $plan->getDurationDays();
        $dto->maxBranches = $plan->getMaxBranches();
        $dto->maxBuses = $plan->getMaxBuses();
        $dto->maxUsers = $plan->getMaxUsers();
        $dto->promoTrialDays = $plan->getPromoTrialDays();
        $dto->promoStartsAt = $plan->getPromoStartsAt();
        $dto->promoEndsAt = $plan->getPromoEndsAt();
        $dto->promoMaxAgencies = $plan->getPromoMaxAgencies();
        $dto->isActive = ActiveStatus::Active === $plan->getStatus();

        foreach ($plan->getPlanFeatures() as $pf) {
            if (null !== $pf->getFeature()) {
                $dto->features->add($pf->getFeature());
            }
        }

        $form = $this->createForm(SubscriptionPlanFormType::class, $dto, ['is_edit' => true]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->syncPlanFromDto($plan, $dto, $actor);

            $this->addFlash('success', sprintf('Les paramètres du forfait [%s] ont été mis à jour.', $plan->getName()));
            return $this->redirectToRoute('admin_platform_plan_index', ['tab' => 'features']);
        }

        return $this->render('admin/platform/subscription_plan/form.html.twig', [
            'page'          => 'plan',
            'is_edit'         => true,
            'plan'            => $plan,
            'form'            => $form->createView(),
            'system_features' => $this->em->getRepository(Feature::class)->findBy(['status' => ActiveStatus::Active], ['name' => 'ASC']),
        ]);
    } //editPlan

    #[Route('/admin/platform/subscription-plans/{id}/toggle', name: 'admin_platform_plan_toggle', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function togglePlan(int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted('plan.write');
        $this->actor();

        if (!$this->isCsrfTokenValid('toggle_plan_' . $id, (string) $request->request->get('_token'))) {
            throw new BadRequestHttpException('Jeton CSRF invalide.');
        }

        $plan = $this->em->getRepository(SubscriptionPlan::class)->find($id);
        if (!$plan instanceof SubscriptionPlan) {
            throw $this->createNotFoundException('Forfait introuvable.');
        }

        $newStatus = ActiveStatus::Active === $plan->getStatus() ? ActiveStatus::Inactive : ActiveStatus::Active;
        $plan->setStatus($newStatus);
        $this->em->flush();

        $this->addFlash('success', sprintf(
            'Le forfait [%s] a été %s.',
            $plan->getName(),
            ActiveStatus::Active === $newStatus ? 'activé' : 'désactivé'
        ));

        return $this->redirectToRoute('admin_platform_plan_index');
    } //togglePlan

    #[Route('/admin/platform/subscription-plans/{id}/delete', name: 'admin_platform_plan_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function deletePlan(int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted('plan.write');
        $this->actor();

        if (!$this->isCsrfTokenValid('delete_plan_' . $id, (string) $request->request->get('_token'))) {
            throw new BadRequestHttpException('Jeton CSRF invalide.');
        }

        $plan = $this->em->getRepository(SubscriptionPlan::class)->find($id);
        if (!$plan instanceof SubscriptionPlan) {
            throw $this->createNotFoundException('Forfait introuvable.');
        }

        $usedCount = (int) $this->em->createQueryBuilder()
            ->select('COUNT(s.id)')
            ->from(\App\Entity\Subscription::class, 's')
            ->andWhere('s.plan = :plan')
            ->setParameter('plan', $plan)
            ->getQuery()
            ->getSingleScalarResult();

        if ($usedCount > 0) {
            $this->addFlash('error', sprintf(
                'Suppression interdite : le forfait [%s] possède déjà %d souscription(s). Vous pouvez uniquement le désactiver.',
                $plan->getName(),
                $usedCount
            ));

            return $this->redirectToRoute('admin_platform_plan_index');
        }

        $oldLinks = $this->em->getRepository(PlanFeature::class)->findBy(['plan' => $plan]);
        foreach ($oldLinks as $link) {
            $this->em->remove($link);
        }

        $planName = $plan->getName();
        $this->em->remove($plan);
        $this->em->flush();

        $this->addFlash('success', sprintf('Le forfait [%s] a été supprimé définitivement.', $planName));

        return $this->redirectToRoute('admin_platform_plan_index');
    } //deletePlan


    #[Route('/admin/platform/features/add', name: 'admin_platform_feature_add', methods: ['GET', 'POST'])]
    public function addFeature(Request $request): Response
    {
        $this->denyAccessUnlessGranted('plan.write');
        $actor = $this->actor();

        $dto = new FeatureFormData();
        $form = $this->createForm(FeatureFormType::class, $dto, ['is_edit' => false]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $feature = (new Feature())
                ->setCode((string) $dto->code)
                ->setName((string) $dto->name)
                ->setDescription($dto->description)
                ->setStatus($dto->isActive ? ActiveStatus::Active : ActiveStatus::Inactive)
                ->setCreatedBy($actor);

            $this->em->persist($feature);
            $this->em->flush();

            $this->addFlash('success', sprintf('La fonctionnalité [%s] a été ajoutée au catalogue.', $feature->getName()));
            return $this->redirectToRoute('admin_platform_plan_index', ['tab' => 'features']);
        }

        return $this->render('admin/platform/feature/form.html.twig', [
            'page'    => 'subscription',
            'is_edit' => false,
            'form'    => $form->createView(),
        ]);
    } //addFeature

    #[Route('/admin/platform/features/{code}/edit', name: 'admin_platform_feature_edit', methods: ['GET', 'POST'])]
    public function editFeature(string $code, Request $request): Response
    {
        $this->denyAccessUnlessGranted('plan.write');
        $this->actor();

        $feature = $this->em->getRepository(Feature::class)->findOneBy(['code' => $code]);
        if (!$feature instanceof Feature) {
            throw $this->createNotFoundException('Fonctionnalité introuvable.');
        }

        $dto = new FeatureFormData();
        $dto->code = $feature->getCode();
        $dto->name = $feature->getName();
        $dto->description = $feature->getDescription();
        $dto->isActive = ActiveStatus::Active === $feature->getStatus();

        $form = $this->createForm(FeatureFormType::class, $dto, ['is_edit' => true]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $feature
                ->setName((string) $dto->name)
                ->setDescription($dto->description)
                ->setStatus($dto->isActive ? ActiveStatus::Active : ActiveStatus::Inactive);

            $this->em->flush();
            $this->addFlash('success', sprintf('Le module [%s] a été mis à jour.', $feature->getCode()));

            return $this->redirectToRoute('admin_platform_plan_index', ['tab' => 'features']);
        }

        return $this->render('admin/platform/feature/form.html.twig', [
            'page'    => 'subscription',
            'is_edit' => true,
            'feature' => $feature,
            'form'    => $form->createView(),
        ]);
    } //editFeature

    #[Route('/admin/platform/features/{code}/toggle', name: 'admin_platform_feature_toggle', methods: ['POST'])]
    public function toggleFeature(string $code, Request $request): Response
    {
        $this->denyAccessUnlessGranted('plan.write');
        $this->actor();

        if (!$this->isCsrfTokenValid('toggle_feature_' . $code, (string) $request->request->get('_token'))) {
            throw new BadRequestHttpException('Jeton CSRF invalide.');
        }

        $feature = $this->em->getRepository(Feature::class)->findOneBy(['code' => $code]);
        if (!$feature instanceof Feature) {
            throw $this->createNotFoundException('Fonctionnalité introuvable.');
        }

        $newStatus = ActiveStatus::Active === $feature->getStatus() ? ActiveStatus::Inactive : ActiveStatus::Active;
        $feature->setStatus($newStatus);
        $this->em->flush();

        $this->addFlash('success', sprintf(
            'Le module [%s] a été %s.',
            $feature->getName(),
            ActiveStatus::Active === $newStatus ? 'activé' : 'désactivé'
        ));

        return $this->redirectToRoute('admin_platform_plan_index', ['tab' => 'features']);
    } //toggleFeature


    private function syncPlanFromDto(SubscriptionPlan $plan, SubscriptionPlanFormData $dto, User $actor): void
    {
        $plan
            ->setName((string) $dto->name)
            ->setPrice(number_format((float) $dto->price, 2, '.', ''))
            ->setCurrency($dto->currency)
            ->setDurationDays((int) $dto->durationDays)
            ->setMaxBranches($dto->maxBranches)
            ->setMaxBuses($dto->maxBuses)
            ->setMaxUsers($dto->maxUsers)
            ->setPromoTrialDays($dto->promoTrialDays)
            ->setPromoStartsAt($dto->promoStartsAt?->setTime(0, 0, 0))
            ->setPromoEndsAt($dto->promoEndsAt?->setTime(23, 59, 59))
            ->setPromoMaxAgencies($dto->promoMaxAgencies)
            ->setStatus($dto->isActive ? ActiveStatus::Active : ActiveStatus::Inactive);

        $this->em->persist($plan);
        $this->em->flush();

        $oldLinks = $this->em->getRepository(PlanFeature::class)->findBy(['plan' => $plan]);
        foreach ($oldLinks as $old) {
            $this->em->remove($old);
        }
        $this->em->flush();

        foreach ($dto->features as $feature) {
            $pf = (new PlanFeature())
                ->setPlan($plan)
                ->setFeature($feature)
                ->setCreatedBy($actor);
            $this->em->persist($pf);
        }
        $this->em->flush();
    } //syncPlanFromDto

    /**
     * Force à avoir une seule promo à la fois.
     */
    private function enforceSingleActiveDiscount(\App\Entity\PlatformDiscount $activeDiscount): void
    {
        if (\App\Enum\PlatformDiscountStatus::Active !== $activeDiscount->getStatus()) {
            return;
        }

        $others = $this->em->getRepository(\App\Entity\PlatformDiscount::class)->findBy([
            'status' => \App\Enum\PlatformDiscountStatus::Active,
        ]);

        foreach ($others as $other) {
            if ($other->getId() !== $activeDiscount->getId()) {
                $other->setStatus(\App\Enum\PlatformDiscountStatus::Cancelled);
            }
        }

        $this->em->flush();
    }
    //enforceSingleActiveDiscount



}
