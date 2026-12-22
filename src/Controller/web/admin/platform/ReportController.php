<?php

declare(strict_types=1);

namespace App\Controller\web\admin\platform;

use App\Controller\web\admin\AbstractAdminController;
use App\Enum\Scope;
use App\Service\PlatformFinancialReportService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class ReportController extends AbstractAdminController
{
    public function __construct(
        private readonly PlatformFinancialReportService $reportService,
    ) {}

    protected function scope(): Scope
    {
        return Scope::Platform;
    }

    #[Route('/admin/platform/reports/finance', name: 'admin_platform_report_finance', methods: ['GET'])]
    public function financeReport(Request $request): Response
    {
        $this->denyAccessUnlessGranted('report.view');
        $this->actor();

        $now = new \DateTimeImmutable();
        $defaultStart = $now->modify('first day of this month');
        $defaultEnd = $now->modify('last day of this month');

        $rawStart = trim((string) $request->query->get('start_date', ''));
        $rawEnd = trim((string) $request->query->get('end_date', ''));

        $startDate = ('' !== $rawStart && false !== ($parsedStart = \DateTimeImmutable::createFromFormat('Y-m-d', $rawStart)))
            ? $parsedStart
            : $defaultStart;
        $endDate = ('' !== $rawEnd && false !== ($parsedEnd = \DateTimeImmutable::createFromFormat('Y-m-d', $rawEnd)))
            ? $parsedEnd
            : $defaultEnd;

        if ($endDate < $startDate) {
            [$startDate, $endDate] = [$endDate, $startDate];
        }

        $report = $this->reportService->buildFinanceReport($startDate, $endDate);

        return $this->render('admin/platform/report/finance.html.twig', [
            'page' => 'report',
        ] + $report);
    }
}
