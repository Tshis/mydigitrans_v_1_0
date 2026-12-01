<?php

declare(strict_types=1);

namespace App\Controller\web\admin\agency\Report;

use App\Controller\web\admin\AbstractAdminController;
use App\Enum\Scope;
use App\Service\AgencyDocumentReportService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class DocumentController extends AbstractAdminController
{
    public function __construct(
        private readonly AgencyDocumentReportService $reportService,
    ) {}

    protected function scope(): Scope
    {
        return Scope::Agency;
    }

    #[Route('/admin/agency/report/documents', name: 'admin_agency_report_document_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyAccessUnlessGranted('report.view');
        $actor = $this->actor();

        $docType = trim((string) $request->query->get('doc_type', '')) ?: null;
        $status = trim((string) $request->query->get('status', '')) ?: null;

        $data = $this->reportService->getDocumentsAuditReport(
            agency: $actor->getAgency(),
            docTypeFilter: $docType,
            statusFilter: $status
        );

        return $this->render('admin/agency/report/document/index.html.twig', [
            'page' => 'report',
        ] + $data);
    }

    #[Route('/admin/agency/report/documents/{id}/details', name: 'admin_agency_report_document_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(int $id): Response
    {
        $this->denyAccessUnlessGranted('report.view');
        $actor = $this->actor();

        $document = $this->reportService->getDocumentDetails($actor->getAgency(), $id);
        if (null === $document) {
            throw $this->createNotFoundException('Document de bord introuvable dans votre agence.');
        }

        return $this->render('admin/agency/report/document/show.html.twig', [
            'page'     => 'report',
            'document' => $document,
        ]);
    }
}
