<?php

declare(strict_types=1);

namespace App\Controller\web\admin\platform;

use App\Controller\web\admin\AbstractAdminController;
use App\Entity\User;
use App\Enum\Scope;
use App\Service\AuditLogger;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class AuditLogController extends AbstractAdminController
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly FormFactoryInterface $formFactory,
    ) {}

    protected function scope(): Scope
    {
        return Scope::Platform;
    }

    #[Route('/admin/platform/audit-logs', name: 'admin_platform_audit_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyAccessUnlessGranted('notification.view');
        $this->actor();

        $rawFilters = [
            'scope'     => trim((string) $request->query->get('scope', '')) ?: null,
            'action'    => trim((string) $request->query->get('action', '')) ?: null,
            'entity'    => trim((string) $request->query->get('entity', '')) ?: null,
            'date_from' => trim((string) $request->query->get('date_from', '')) ?: null,
            'date_to'   => trim((string) $request->query->get('date_to', '')) ?: null,
        ];

        $overview = $this->auditLogger->listPlatformLogs($rawFilters);

        $filterForm = $this->formFactory->createNamedBuilder('', options: [
            'method'          => 'GET',
            'csrf_protection' => false,
        ])
            ->add('scope', ChoiceType::class, [
                'required'           => false,
                'placeholder'        => '-- Tous (Plateforme, Agences & Partenaires) --',
                'choices'            => [
                    'Plateforme uniquement'            => 'platform',
                    'Agences uniquement'               => 'agency',
                    'Apporteurs d\'affaires uniquement' => 'partner',
                ],
                'data'               => $rawFilters['scope'],
                'attr'               => ['class' => 'admin-bus-layout-add-select'],
            ])

            ->add('action', ChoiceType::class, [
                'required'           => false,
                'placeholder'        => '-- Toutes les actions --',
                'choices'            => array_flip($overview['action_choices']),
                'autocomplete'       => true,
                'tom_select_options' => [
                    'plugins'          => ['dropdown_input'],
                    'allowEmptyOption' => true,
                    'maxOptions'       => null,
                ],
                'data'               => $rawFilters['action'],
                'attr'               => ['class' => 'admin-bus-layout-add-select'],
            ])
            ->add('entity', ChoiceType::class, [
                'required'           => false,
                'placeholder'        => '-- Toutes les entités --',
                'choices'            => array_flip($overview['entity_choices']),
                'autocomplete'       => true,
                'tom_select_options' => [
                    'plugins'          => ['dropdown_input'],
                    'allowEmptyOption' => true,
                    'maxOptions'       => null,
                ],
                'data'               => $rawFilters['entity'],
                'attr'               => ['class' => 'admin-bus-layout-add-select'],
            ])
            ->add('user', \App\Form\platform\AuditUserAutocompleteField::class, [
                'required' => false,
            ])

            ->add('date_from', DateType::class, [
                'required' => false,
                'widget'   => 'single_text',
                'input'    => 'string',
                'data'     => $rawFilters['date_from'],
                'attr'     => ['class' => 'admin-bus-layout-add-input'],
            ])
            ->add('date_to', DateType::class, [
                'required' => false,
                'widget'   => 'single_text',
                'input'    => 'string',
                'data'     => $rawFilters['date_to'],
                'attr'     => ['class' => 'admin-bus-layout-add-input'],
            ])
            ->getForm();

        $filterForm->handleRequest($request);

        /** @var User|null $selectedUser */
        $selectedUser = $filterForm->get('user')->getData();
        if ($selectedUser instanceof User) {
            $rawFilters['user'] = $selectedUser;
            $overview = $this->auditLogger->listPlatformLogs($rawFilters);
        }

        return $this->render('admin/platform/audit/index.html.twig', [
            'page'           => 'audit',
            'filter_form'    => $filterForm->createView(),
            'logs'           => $overview['logs'],
            'action_choices' => $overview['action_choices'],
            'entity_choices' => $overview['entity_choices'],
            'has_active'     => $overview['has_filters'],
        ]);
    }

    #[Route('/admin/platform/audit-logs/{id}', name: 'admin_platform_audit_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(int $id): Response
    {
        $this->denyAccessUnlessGranted('notification.view');
        $this->actor();

        $log = $this->auditLogger->findPlatformAuditLog($id);
        if (null === $log) {
            throw $this->createNotFoundException('Entrée du journal d\'audit introuvable.');
        }

        return $this->render('admin/platform/audit/show.html.twig', [
            'page' => 'audit',
            'log'  => $log,
        ]);
    }
}
