<?php

declare(strict_types=1);

namespace App\Controller\web\admin\agency\Report;

use App\Controller\web\admin\AbstractAdminController;
use App\Enum\Scope;
use App\Service\AgencyFinancialReportService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class FinancialController extends AbstractAdminController
{
    public function __construct(
        private readonly AgencyFinancialReportService $reportService,
    ) {}

    protected function scope(): Scope
    {
        return Scope::Agency;
    }

    #[Route('/admin/agency/report/financial', name: 'admin_agency_report_financial_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyAccessUnlessGranted('report.view');
        $actor = $this->actor();

        $defaultFrom = (new \DateTimeImmutable('first day of this month'))->format('Y-m-d');
        $defaultTo = (new \DateTimeImmutable())->format('Y-m-d');

        $dateFrom = trim((string) $request->query->get('date_from', $defaultFrom)) ?: $defaultFrom;
        $dateTo = trim((string) $request->query->get('date_to', $defaultTo)) ?: $defaultTo;
        $branchCode = trim((string) $request->query->get('branch_code', '')) ?: null;

        $data = $this->reportService->getConsolidationReport(
            agency: $actor->getAgency(),
            restrictedBranch: $actor->getBranch(),
            dateFrom: $dateFrom,
            dateTo: $dateTo,
            branchCodeFilter: $branchCode
        );

        return $this->render('admin/agency/report/financial/index.html.twig', [
            'page' => 'report',
        ] + $data);
    }

    #[Route('/admin/agency/report/financial/{date}/{branch_code}/details', name: 'admin_agency_report_financial_show', methods: ['GET'])]
    public function show(string $date, string $branch_code): Response
    {
        $this->denyAccessUnlessGranted('report.view');
        $actor = $this->actor();

        if (null !== $actor->getBranch() && $actor->getBranch()->getCode() !== $branch_code) {
            throw $this->createAccessDeniedException('Vous ne pouvez consulter que les écritures de votre succursale.');
        }


        $data = $this->reportService->getDayDetails(
            agency: $actor->getAgency(),
            dateStr: $date,
            branchCode: $branch_code
        );

        return $this->render('admin/agency/report/financial/show.html.twig', [
            'page' => 'report',
        ] + $data);
    }
}
