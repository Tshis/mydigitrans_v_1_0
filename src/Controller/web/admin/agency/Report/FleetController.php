<?php

declare(strict_types=1);

namespace App\Controller\web\admin\agency\Report;

use App\Controller\web\admin\AbstractAdminController;
use App\Enum\Scope;
use App\Service\AgencyFleetReportService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class FleetController extends AbstractAdminController
{
    public function __construct(
        private readonly AgencyFleetReportService $reportService,
    ) {}

    protected function scope(): Scope
    {
        return Scope::Agency;
    }

    #[Route('/admin/agency/report/fleet/home', name: 'admin_agency_report_fleet_index', requirements: ['plate' => '.+'], methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyAccessUnlessGranted('report.view');
        $actor = $this->actor();

        $defaultFrom = (new \DateTimeImmutable('first day of this month'))->format('Y-m-d');
        $defaultTo = (new \DateTimeImmutable())->format('Y-m-d');

        $dateFrom = trim((string) $request->query->get('date_from', $defaultFrom)) ?: $defaultFrom;
        $dateTo = trim((string) $request->query->get('date_to', $defaultTo)) ?: $defaultTo;

        $data = $this->reportService->getFleetProfitabilityReport(
            agency: $actor->getAgency(),
            dateFrom: $dateFrom,
            dateTo: $dateTo
        );

        return $this->render('admin/agency/report/fleet/index.html.twig', [
            'page' => 'report',
        ] + $data);
    }

    #[Route('/admin/agency/reports/fleet/{plate}/show', name: 'admin_agency_report_fleet_show', requirements: ['plate' => '.+'], methods: ['GET'])]
    public function show(string $plate): Response
    {
        $this->denyAccessUnlessGranted('report.view');
        $actor = $this->actor();

        $data = $this->reportService->getVehicleAnalytics(
            agency: $actor->getAgency(),
            plateNumber: urldecode($plate)
        );

        return $this->render('admin/agency/report/fleet/show.html.twig', [
            'page' => 'report',
        ] + $data);
    }
}
