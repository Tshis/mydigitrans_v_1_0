<?php

declare(strict_types=1);

namespace App\Controller\web\admin\agency\Report;

use App\Controller\web\admin\AbstractAdminController;
use App\Enum\Scope;
use App\Service\AgencyShipmentReportService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class ShipmentController extends AbstractAdminController
{
    public function __construct(
        private readonly AgencyShipmentReportService $reportService,
    ) {}

    protected function scope(): Scope
    {
        return Scope::Agency;
    }

    #[Route('/admin/agency/report/shipment/home', name: 'admin_agency_report_shipment_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyAccessUnlessGranted('report.view');
        $actor = $this->actor();

        $defaultFrom = (new \DateTimeImmutable('first day of this month'))->format('Y-m-d');
        $defaultTo = (new \DateTimeImmutable())->format('Y-m-d');

        $dateFrom = trim((string) $request->query->get('date_from', $defaultFrom)) ?: $defaultFrom;
        $dateTo = trim((string) $request->query->get('date_to', $defaultTo)) ?: $defaultTo;

        $data = $this->reportService->getShipmentSummaryReport(
            agency: $actor->getAgency(),
            restrictedBranch: $actor->getBranch(),
            dateFrom: $dateFrom,
            dateTo: $dateTo
        );

        return $this->render('admin/agency/report/shipment/index.html.twig', [
            'page' => 'report',
        ] + $data);
    }

    #[Route('/admin/agency/reports/shipment/{branch_code}/show', name: 'admin_agency_report_shipment_show', methods: ['GET'])]
    public function show(string $branch_code, Request $request): Response
    {
        $this->denyAccessUnlessGranted('report.view');
        $actor = $this->actor();

        if (null !== $actor->getBranch() && $actor->getBranch()->getCode() !== $branch_code) {
            throw $this->createAccessDeniedException('Vous ne pouvez consulter que les expéditions de votre succursale.');
        }


        $defaultFrom = (new \DateTimeImmutable('first day of this month'))->format('Y-m-d');
        $defaultTo = (new \DateTimeImmutable())->format('Y-m-d');

        $dateFrom = trim((string) $request->query->get('date_from', $defaultFrom)) ?: $defaultFrom;
        $dateTo = trim((string) $request->query->get('date_to', $defaultTo)) ?: $defaultTo;

        $data = $this->reportService->getBranchShipmentJournal(
            agency: $actor->getAgency(),
            branchCode: $branch_code,
            dateFrom: $dateFrom,
            dateTo: $dateTo
        );

        return $this->render('admin/agency/report/shipment/show.html.twig', [
            'page' => 'report',
        ] + $data);
    }
}
