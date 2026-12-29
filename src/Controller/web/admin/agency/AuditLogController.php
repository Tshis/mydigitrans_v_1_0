<?php

declare(strict_types=1);

namespace App\Controller\web\admin\agency;

use App\Controller\web\admin\AbstractAdminController;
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
        return Scope::Agency;
    }

    #[Route('/admin/agency/audit-logs', name: 'admin_agency_audit_log_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyAccessUnlessGranted('report.view', message: 'Accès non autorisé');
        $agency = $this->actor()->getAgency();

        $rawFilters = [
            'user_id'   => ctype_digit((string) $request->query->get('user_id', '')) ? (int) $request->query->get('user_id') : null,
            'action'    => trim((string) $request->query->get('action', '')) ?: null,
            'entity'    => trim((string) $request->query->get('entity', '')) ?: null,
            'date_from' => trim((string) $request->query->get('date_from', '')) ?: null,
            'date_to'   => trim((string) $request->query->get('date_to', '')) ?: null,
        ];

        $data = $this->auditLogger->listAgencyAuditLogs($agency, $rawFilters);

        $userChoices = [];
        foreach ($data['users'] as $u) {
            $userChoices[(string) $u->getFullName()] = (int) $u->getId();
        }

        $filterForm = $this->formFactory->createNamedBuilder('', options: [
            'method'          => 'GET',
            'csrf_protection' => false,
        ])
            ->add('action', ChoiceType::class, [
                'required'     => false,
                'placeholder'  => '-- Toutes les actions --',
                'choices'      => array_flip($data['action_choices']),
                'autocomplete' => true,
                'tom_select_options' => [
                    'plugins'          => ['dropdown_input'],
                    'allowEmptyOption' => true,
                    'maxOptions'       => null,
                ],
                'data'         => $rawFilters['action'],
                'attr'         => ['class' => 'admin-bus-layout-add-select'],
            ])
            ->add('entity', ChoiceType::class, [
                'required'     => false,
                'placeholder'  => '-- Toutes les entités --',
                'choices'      => array_flip($data['entity_choices']),
                'autocomplete' => true,
                'tom_select_options' => [
                    'plugins'          => ['dropdown_input'],
                    'allowEmptyOption' => true,
                    'maxOptions'       => null,
                ],
                'data'         => $rawFilters['entity'],
                'attr'         => ['class' => 'admin-bus-layout-add-select'],
            ])
            ->add('user_id', ChoiceType::class, [
                'required'     => false,
                'placeholder'  => '-- Tous les agents --',
                'choices'      => $userChoices,
                'autocomplete' => true,
                'tom_select_options' => [
                    'plugins'          => ['dropdown_input'],
                    'allowEmptyOption' => true,
                    'maxOptions'       => null,
                ],
                'data'         => $rawFilters['user_id'],
                'attr'         => ['class' => 'admin-bus-layout-add-select'],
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

        return $this->render('admin/agency/audit/index.html.twig', [
            'page'           => 'audit_log',
            'filter_form'    => $filterForm->createView(),
            'logs'           => $data['logs'],
            'action_choices' => $data['action_choices'],
            'entity_choices' => $data['entity_choices'],
            'has_filters' => $data['has_filters'],
        ]);
    }

    #[Route('/admin/agency/audit-logs/{id}', name: 'admin_agency_audit_log_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(int $id): Response
    {
        $this->denyAccessUnlessGranted('report.view', message: 'Accès non autorisé');
        $log = $this->auditLogger->findAgencyAuditLog($this->actor()->getAgency(), $id);

        if (null === $log) {
            throw $this->createNotFoundException('Journal d\'audit introuvable.');
        }

        return $this->render('admin/agency/audit/show.html.twig', [
            'page'         => 'audit_log',
            'log'          => $log,
            'action_label' => $this->auditLogger->translateAction($log->getAction()->value),
            'entity_label' => $this->auditLogger->translateEntity((string) $log->getEntityName()),
        ]);
    }
}
