<?php

declare(strict_types=1);

namespace App\Controller\web\admin\agency\Report;

use App\Controller\web\admin\AbstractAdminController;
use App\Enum\Scope;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class ReportController extends AbstractAdminController
{
    protected function scope(): Scope
    {
        return Scope::Agency;
    }

    #[Route('/admin/agency/report/reports', name: 'admin_agency_report_index', methods: ['GET'])]
    public function index(): Response
    {
        $this->denyAccessUnlessGranted('report.view');
        $this->actor();

        return $this->render('admin/agency/report/center.html.twig', [
            'page' => 'report',
        ]);
    }
}
