<?php

declare(strict_types=1);

namespace App\Controller\web\admin\platform;

use App\Controller\web\admin\AbstractAdminController;
use App\Enum\Scope;
use App\Service\PlatformDashboardService;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class DashboardController extends AbstractAdminController
{
    public function __construct(
        private readonly PlatformDashboardService $dashboardService,
    ) {}

    protected function scope(): Scope
    {
        return Scope::Platform;
    }

    #[Route('/admin/platform/dashboard', name: 'admin_platform_dashboard', methods: ['GET'])]
    public function index(): Response
    {
        $this->actor();

        return $this->render('admin/platform/dashboard/dashboard.html.twig', [
            'page' => 'dashboard',
        ] + $this->dashboardService->getOverview());
    }
}
