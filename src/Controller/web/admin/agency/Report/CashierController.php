<?php

declare(strict_types=1);

namespace App\Controller\web\admin\agency\Report;

use App\Controller\web\admin\AbstractAdminController;
use App\Enum\Scope;
use App\Service\AgencyCashierReportService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class CashierController extends AbstractAdminController
{
    public function __construct(
        private readonly AgencyCashierReportService $reportService,
    ) {}

    protected function scope(): Scope
    {
        return Scope::Agency;
    }

    #[Route('/admin/agency/report/cashiers', name: 'admin_agency_report_cashier_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyAccessUnlessGranted('report.view');
        $actor = $this->actor();

        $defaultFrom = (new \DateTimeImmutable('first day of this month'))->format('Y-m-d');
        $defaultTo = (new \DateTimeImmutable())->format('Y-m-d');

        $dateFrom = trim((string) $request->query->get('date_from', $defaultFrom)) ?: $defaultFrom;
        $dateTo = trim((string) $request->query->get('date_to', $defaultTo)) ?: $defaultTo;
        $cashierCode = trim((string) $request->query->get('cashier_code', '')) ?: null;

        $data = $this->reportService->getCashiersAuditReport(
            agency: $actor->getAgency(),
            restrictedBranch: $actor->getBranch(),
            dateFrom: $dateFrom,
            dateTo: $dateTo,
            cashierCodeFilter: $cashierCode
        );

        return $this->render('admin/agency/report/cashier/index.html.twig', [
            'page' => 'report',
        ] + $data);
    }

    #[Route('/admin/agency/report/cashier/{code}/{from}/{to}', name: 'admin_agency_report_cashier_show', methods: ['GET'])]
    public function show(string $code, string $from, string $to, Request $request): Response
    {

        $this->denyAccessUnlessGranted('report.view');
        $actor = $this->actor();

        $effectiveFrom = trim((string) $request->query->get('date_from', $from)) ?: $from;
        $effectiveTo = trim((string) $request->query->get('date_to', $to)) ?: $to;

        $data = $this->reportService->getSingleCashierReport(
            agency: $actor->getAgency(),
            cashierCode: $code,
            dateFrom: $effectiveFrom,
            dateTo: $effectiveTo
        );

        return $this->render('admin/agency/report/cashier/show.html.twig', [
            'page' => 'report',
        ] + $data);
    }
}
