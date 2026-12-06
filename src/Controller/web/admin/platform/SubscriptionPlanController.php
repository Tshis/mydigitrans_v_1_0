<?php

declare(strict_types=1);

namespace App\Controller\web\admin\platform;

use App\Controller\web\admin\AbstractAdminController;
use App\Entity\Currency;
use App\Entity\Feature;
use App\Entity\PlanFeature;
use App\Entity\SubscriptionPlan;
use App\Enum\ActiveStatus;
use App\Enum\Scope;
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

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('platform_plan_form', (string) $request->request->get('_token'))) {
                throw new BadRequestHttpException('Jeton CSRF invalide.');
            }

            try {
                $plan = new SubscriptionPlan();
                $plan->setCreatedBy($actor);
                $this->hydrateAndSavePlan($plan, $request->request->all(), $actor);

                $this->addFlash('success', sprintf('Le forfait [%s] a été créé et publié.', $plan->getName()));
                return $this->redirectToRoute('admin_platform_subscription_index');
            } catch (\Throwable $e) {
                $this->addFlash('error', $e->getMessage());
            }
        }

        return $this->render('admin/platform/subscription_plan/form.html.twig', [
            'page'                 => 'subscription',
            'is_edit'              => false,
            'currencies'           => $this->em->getRepository(Currency::class)->findBy([], ['code' => 'ASC']),
            'system_features'      => $this->em->getRepository(Feature::class)->findBy(['status' => ActiveStatus::Active], ['name' => 'ASC']),
            'plan_active_features' => [],
        ]);
    }

    #[Route('/admin/platform/subscription-plans/{id}/edit', name: 'admin_platform_plan_edit', methods: ['GET', 'POST'])]
    public function editPlan(int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted('plan.write');
        $actor = $this->actor();

        $plan = $this->em->getRepository(SubscriptionPlan::class)->find($id);
        if (!$plan instanceof SubscriptionPlan) {
            throw $this->createNotFoundException('Forfait introuvable.');
        }

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('platform_plan_form', (string) $request->request->get('_token'))) {
                throw new BadRequestHttpException('Jeton CSRF invalide.');
            }

            try {
                $this->hydrateAndSavePlan($plan, $request->request->all(), $actor);

                $this->addFlash('success', sprintf('Les paramètres du forfait [%s] ont été mis à jour.', $plan->getName()));
                return $this->redirectToRoute('admin_platform_subscription_index');
            } catch (\Throwable $e) {
                $this->addFlash('error', $e->getMessage());
            }
        }

        $activeCodes = [];
        foreach ($plan->getPlanFeatures() as $pf) {
            if (null !== $pf->getFeature()?->getCode()) {
                $activeCodes[] = (string) $pf->getFeature()->getCode();
            }
        }

        return $this->render('admin/platform/subscription_plan/form.html.twig', [
            'page'                 => 'subscription',
            'is_edit'              => true,
            'plan'                 => [
                'id'               => $plan->getId(),
                'name'             => $plan->getName(),
                'price'            => $plan->getPrice(),
                'currency'         => $plan->getCurrency()?->getCode(),
                'duration_days'    => $plan->getDurationDays(),
                'max_branches'     => $plan->getMaxBranches(),
                'max_buses'        => $plan->getMaxBuses(),
                'max_users'        => $plan->getMaxUsers(),
                'promo_trial_days' => $plan->getPromoTrialDays(),
                'promo_starts_at'  => $plan->getPromoStartsAt(),
                'promo_ends_at'    => $plan->getPromoEndsAt(),
                'status'           => $plan->getStatus()->value,
            ],
            'currencies'           => $this->em->getRepository(Currency::class)->findBy([], ['code' => 'ASC']),
            'system_features'      => $this->em->getRepository(Feature::class)->findBy(['status' => ActiveStatus::Active], ['name' => 'ASC']),
            'plan_active_features' => $activeCodes,
        ]);
    }

    #[Route('/admin/platform/features/add', name: 'admin_platform_feature_add', methods: ['GET', 'POST'])]
    public function addFeature(Request $request): Response
    {
        $this->denyAccessUnlessGranted('plan.write');
        $actor = $this->actor();

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('platform_feature_form', (string) $request->request->get('_token'))) {
                throw new BadRequestHttpException('Jeton CSRF invalide.');
            }

            $code = strtolower(trim((string) $request->request->get('code')));
            $name = trim((string) $request->request->get('name'));
            $desc = trim((string) $request->request->get('description'));

            if ('' === $code || '' === $name) {
                $this->addFlash('error', 'Le code technique et le nom du module sont obligatoires.');
            } else {
                $feature = (new Feature())
                    ->setCode($code)
                    ->setName($name)
                    ->setDescription('' !== $desc ? $desc : null)
                    ->setStatus($request->request->has('status') ? ActiveStatus::Active : ActiveStatus::Inactive)
                    ->setCreatedBy($actor);

                $this->em->persist($feature);
                $this->em->flush();

                $this->addFlash('success', sprintf('La fonctionnalité [%s] a été ajoutée au catalogue.', $name));
                return $this->redirectToRoute('admin_platform_subscription_index');
            }
        }

        return $this->render('admin/platform/feature/form.html.twig', [
            'page'    => 'subscription',
            'is_edit' => false,
        ]);
    }

    #[Route('/admin/platform/features/{code}/edit', name: 'admin_platform_feature_edit', methods: ['GET', 'POST'])]
    public function editFeature(string $code, Request $request): Response
    {
        $this->denyAccessUnlessGranted('plan.write');
        $this->actor();

        $feature = $this->em->getRepository(Feature::class)->findOneBy(['code' => $code]);
        if (!$feature instanceof Feature) {
            throw $this->createNotFoundException('Fonctionnalité introuvable.');
        }

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('platform_feature_form', (string) $request->request->get('_token'))) {
                throw new BadRequestHttpException('Jeton CSRF invalide.');
            }

            $feature
                ->setName(trim((string) $request->request->get('name')))
                ->setDescription(trim((string) $request->request->get('description')) ?: null)
                ->setStatus($request->request->has('status') ? ActiveStatus::Active : ActiveStatus::Inactive);

            $this->em->flush();
            $this->addFlash('success', sprintf('Le module [%s] a été mis à jour.', $feature->getCode()));

            return $this->redirectToRoute('admin_platform_subscription_index');
        }

        return $this->render('admin/platform/feature/form.html.twig', [
            'page'    => 'subscription',
            'is_edit' => true,
            'feature' => [
                'code'        => $feature->getCode(),
                'name'        => $feature->getName(),
                'description' => $feature->getDescription(),
                'status'      => $feature->getStatus()->value,
            ],
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function hydrateAndSavePlan(SubscriptionPlan $plan, array $payload, \App\Entity\User $actor): void
    {
        $currencyCode = strtoupper(trim((string) ($payload['currency'] ?? 'USD')));
        $currency = $this->em->getRepository(Currency::class)->findOneBy(['code' => $currencyCode]);
        if (!$currency instanceof Currency) {
            throw new \DomainException(sprintf('Devise [%s] introuvable en base.', $currencyCode));
        }

        $parseNullableInt = static function (mixed $val): ?int {
            $str = trim((string) ($val ?? ''));
            return '' === $str ? null : max(0, (int) $str);
        };

        $promoDays = $parseNullableInt($payload['promo_trial_days'] ?? null);
        $promoStartStr = trim((string) ($payload['promo_starts_at'] ?? ''));
        $promoEndStr = trim((string) ($payload['promo_ends_at'] ?? ''));

        $plan
            ->setName(trim((string) ($payload['name'] ?? '')))
            ->setPrice(number_format((float) ($payload['price'] ?? 0), 2, '.', ''))
            ->setCurrency($currency)
            ->setDurationDays(max(1, (int) ($payload['duration_days'] ?? 30)))
            ->setMaxBranches($parseNullableInt($payload['max_branches'] ?? null))
            ->setMaxBuses($parseNullableInt($payload['max_buses'] ?? null))
            ->setMaxUsers($parseNullableInt($payload['max_users'] ?? null))
            ->setPromoTrialDays($promoDays)
            ->setPromoStartsAt('' !== $promoStartStr ? new \DateTimeImmutable($promoStartStr . ' 00:00:00') : null)
            ->setPromoEndsAt('' !== $promoEndStr ? new \DateTimeImmutable($promoEndStr . ' 23:59:59') : null)
            ->setStatus(isset($payload['status']) ? ActiveStatus::Active : ActiveStatus::Inactive);
        $this->em->persist($plan);
        $this->em->flush();
        // Réalignement des PlanFeature
        $oldLinks = $this->em->getRepository(PlanFeature::class)->findBy(['plan' => $plan]);
        foreach ($oldLinks as $old) {
            $this->em->remove($old);
        }
        $this->em->flush();
        /** @var list $selectedCodes */
        $selectedCodes = \is_array($payload['features'] ?? null) ? $payload['features'] : [];
        foreach ($selectedCodes as $code) {
            $feature = $this->em->getRepository(Feature::class)->findOneBy(['code' => $code]);
            if ($feature instanceof Feature) {
                $pf = (new PlanFeature())
                    ->setPlan($plan)
                    ->setFeature($feature)
                    ->setCreatedBy($actor);
                $this->em->persist($pf);
            }
        }
        $this->em->flush();
    }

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
    }
}
