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
            return $this->redirectToRoute('admin_platform_subscription_index');
        }

        return $this->render('admin/platform/subscription_plan/form.html.twig', [
            'page'            => 'subscription',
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
            return $this->redirectToRoute('admin_platform_subscription_index');
        }

        return $this->render('admin/platform/subscription_plan/form.html.twig', [
            'page'            => 'subscription',
            'is_edit'         => true,
            'plan'            => $plan,
            'form'            => $form->createView(),
            'system_features' => $this->em->getRepository(Feature::class)->findBy(['status' => ActiveStatus::Active], ['name' => 'ASC']),
        ]);
    } //editPlan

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
            return $this->redirectToRoute('admin_platform_subscription_index');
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

            return $this->redirectToRoute('admin_platform_subscription_index');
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

        return $this->redirectToRoute('admin_platform_subscription_index');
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
