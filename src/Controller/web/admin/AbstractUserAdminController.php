<?php

declare(strict_types=1);

namespace App\Controller\web\admin;

use App\Dto\admin\AgentData;
use App\Enum\Scope;
use App\Exception\AgentManagementException;
use App\Form\AgentType;
use App\Security\PermissionResolver;
use App\Service\UserManagementService;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Contrôleur d'administration pour la gestion des collaborateurs (générique).
 */
abstract class AbstractUserAdminController extends AbstractAdminController
{
    // Injection implicite du PermissionResolver par Symfony
    public function __construct(
        protected readonly PermissionResolver $permissionResolver
    ) {}

    abstract protected function scope(): Scope;

    protected function listAction(Request $request, UserManagementService $users): Response
    {
        $this->denyAccessUnlessGranted('user.view');
        $actor = $this->actor();

        $canFilterBranch = Scope::Agency === $this->scope() && null === UserManagementService::actorBranch($actor);

        $branchFilterFormView = null;
        $selectedBranch = null;

        if ($canFilterBranch) {
            $branchFilterForm = $this->createFormBuilder(null, ['method' => 'GET', 'csrf_protection' => false])
                ->add('branch', \App\Form\agency\AgencyBranchAutocompleteField::class, [
                    'label'    => 'Succursale / Affectation',
                    'required' => false,
                ])
                ->getForm();
            $branchFilterForm->handleRequest($request);
            $selectedBranch = $branchFilterForm->get('branch')->getData();
            $branchFilterFormView = $branchFilterForm->createView();
        }

        $filters = [
            'search' => trim((string) $request->query->get('search', '')),
            'branch' => $selectedBranch,
            'status' => (string) $request->query->get('status', ''),
        ];

        $hasActiveFilters = '' !== $filters['search'] || null !== $selectedBranch || '' !== $filters['status'];

        return $this->render('admin/agent/index.html.twig', [
            'page'               => 'agent',
            'route_prefix'       => $this->routePrefix(),
            'is_agency_scope'    => Scope::Agency === $this->scope(),
            'can_filter_branch'  => $canFilterBranch,
            'branch_filter_form' => $branchFilterFormView,
            'users'              => $users->listAgents($actor, $filters),
            'filters'            => $filters + ['has_active' => $hasActiveFilters],
        ]);
    }


    protected function formAction(Request $request, UserManagementService $users, ?string $code): Response
    {
        $actor = $this->actor();
        $isEdit = null !== $code;
        $agent = null;
        $data = new AgentData();

        if ($isEdit) {
            $agent = $users->findAgent($actor, $code) ?? throw $this->createNotFoundException('Utilisateur introuvable.');
            // 🟢 Utilisation de la permission universelle pointée
            $this->denyAccessUnlessGranted('user.write', $agent);
            $users->fill($data, $agent);
        } else {
            // 🟢 Utilisation de la permission universelle pointée
            $this->denyAccessUnlessGranted('user.write', $data);
            $data->branchCode = UserManagementService::actorBranch($actor)?->getCode();
        }

        // 🟢 Utilisation de la permission universelle pointée
        $canActivate = $this->isGranted('user.activate', $agent ?? $data);
        if (!$isEdit) {
            $data->isActive = $canActivate ? '1' : '0';
        }

        $isSelf = null !== $agent && $agent->getId() === $actor->getId();

        $form = $this->createForm(AgentType::class, $data, [
            'is_edit' => $isEdit,
            'identity_only' => $isSelf,
            'with_branch' => Scope::Agency === $this->scope(),
            'can_choose_general' => null === UserManagementService::actorBranch($actor),
            'can_activate' => $canActivate,
            'branches' => $users->branchOptions($actor),
            'roles' => $users->assignableRoles($actor),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                if ($isEdit) {
                    $users->update($actor, $agent, $data);

                    // 🟢 VIDAGE DU CACHE : On réinitialise la mémoire RBAC de l'agent modifié
                    $this->permissionResolver->resetCacheForUser($agent);

                    // 🟢 AUTO-RAFRAÎCHISSEMENT : Si l'admin a modifié son propre compte, on re-sérialise son Token immédiatement
                    if ($isSelf) {
                        $token = new UsernamePasswordToken($agent, 'main', $agent->getRoles());
                        $this->container->get('security.token_storage')->setToken($token);
                        $request->getSession()->set('_security_main', serialize($token));
                    }

                    $this->addFlash('success', sprintf('Le compte de %s %s a été mis à jour.', $data->firstname, $data->lastname));
                } else {
                    $this->denyAccessUnlessGranted('user.write', $data);
                    $users->create($actor, $data);
                    $this->addFlash('success', sprintf('Le compte de %s %s a été déployé.', $data->firstname, $data->lastname));
                }

                return $this->redirectToRoute($this->routePrefix() . '_agent_index');
            } catch (AgentManagementException $e) {
                foreach ($e->getErrors() as $field => $message) {
                    ($form->has($field) ? $form->get($field) : $form)->addError(new FormError($message));
                }
            }
        }

        return $this->render('admin/agent/form.html.twig', [
            'page' => 'agent', // Synchronisé avec la sidebar
            'isEdit' => $isEdit,
            'identity_only' => $isSelf,
            'form' => $form->createView(),
            'route_prefix' => $this->routePrefix(),
            'is_agency_scope' => Scope::Agency === $this->scope(),
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    protected function showAction(UserManagementService $users, string $code): Response
    {
        // 🟢 Utilisation de la permission universelle pointée
        $this->denyAccessUnlessGranted('user.view');
        $actor = $this->actor();

        $agent = $users->findAgent($actor, $code) ?? throw $this->createNotFoundException('Utilisateur introuvable.');

        return $this->render('admin/agent/show.html.twig', [
            'page' => 'agent', // Synchronisé avec la sidebar
            'route_prefix' => $this->routePrefix(),
            'agent' => $users->agentView($agent),
            // 🟢 Utilisation de la permission universelle pointée
            'can_manage' => $this->isGranted('user.write', $agent),
        ]);
    }


    protected function forceLogoutAction(
        Request $request,
        UserManagementService $users,
        string $code,
        \Doctrine\ORM\EntityManagerInterface $em,
        \App\Service\AuditLogger $auditLogger
    ): Response {
        $this->denyAccessUnlessGranted('user.write');
        $actor = $this->actor();

        if (!$this->isCsrfTokenValid('force_logout_' . $code, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        $agent = $users->findAgent($actor, $code) ?? throw $this->createNotFoundException('Collaborateur introuvable.');
        $agent->setIsOnline(false);
        $em->persist($agent);

        $auditLogger->log(
            action: \App\Enum\AuditAction::Logout,
            entityName: 'User',
            entityId: $agent->getId(),
            newValues: ['forced_by' => $actor->getEmail()],
            actor: $actor,
            flush: false
        );

        $em->flush();
        $this->addFlash('success', sprintf('La session de %s a été réinitialisée : l\'utilisateur est déconnecté de tous les appareils.', $agent->getFullName()));

        return $this->redirectToRoute($this->routePrefix() . '_agent_show', ['code' => $agent->getCode()]);
    }
}
