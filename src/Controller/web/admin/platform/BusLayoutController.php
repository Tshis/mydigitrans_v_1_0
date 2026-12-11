<?php

declare(strict_types=1);

namespace App\Controller\web\admin\platform;

use App\Controller\web\admin\AbstractAdminController;
use App\Dto\admin\platform\BusLayoutEditData;
use App\Entity\Bus;
use App\Entity\BusLayout;
use App\Enum\Scope;
use App\Form\platform\BusLayoutAutocompleteField;
use App\Form\platform\BusLayoutEditType;
use App\Service\BusLayoutGridBuilder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class BusLayoutController extends AbstractAdminController
{
    public function __construct(
        private readonly EntityManagerInterface $em
    ) {}

    protected function scope(): Scope
    {
        return Scope::Platform;
    }

    #[Route('/admin/platform/bus-layouts', name: 'admin_platform_bus_layout_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyAccessUnlessGranted('bus_layout.view');
        $this->actor();

        $activeCount = (int) $this->em->getRepository(BusLayout::class)->count([
            'agency'      => null,
            'isValidated' => true,
        ]);
        $inactiveCount = (int) $this->em->getRepository(BusLayout::class)->count([
            'agency'      => null,
            'isValidated' => false,
        ]);

        $filterForm = $this->createFormBuilder(null, ['method' => 'GET', 'csrf_protection' => false])
            ->add('layout', BusLayoutAutocompleteField::class, [
                'label'    => 'Rechercher un Gabarit',
                'required' => false,
            ])
            ->getForm();
        $filterForm->handleRequest($request);

        /** @var BusLayout|null $selectedLayout */
        $selectedLayout = $filterForm->get('layout')->getData();
        // Par défaut à l'index, on n'affiche que les gabarits actifs
        $statusFilter = trim((string) $request->query->get('status', 'active'));
        $hasFilters = null !== $selectedLayout || 'active' !== $statusFilter;

        $qb = $this->em->createQueryBuilder()
            ->select('l')
            ->from(BusLayout::class, 'l')
            ->andWhere('l.agency IS NULL')
            ->orderBy('l.createdAt', 'DESC')
            ->setMaxResults(25);

        if (null !== $selectedLayout) {
            $qb->andWhere('l = :sel')->setParameter('sel', $selectedLayout);
        } elseif ('active' === $statusFilter) {
            $qb->andWhere('l.isValidated = :val')->setParameter('val', true);
        } elseif ('inactive' === $statusFilter) {
            $qb->andWhere('l.isValidated = :val')->setParameter('val', false);
        }

        /** @var list<BusLayout> $layoutsList */
        $layoutsList = $qb->getQuery()->getResult();

        // Comptage du nombre de bus déployés sur chaque gabarit
        /** @var list<array{layoutId: int, busCount: string}> $busCounts */
        $busCounts = $this->em->createQueryBuilder()
            ->select('IDENTITY(b.busLayout) AS layoutId', 'COUNT(b.id) AS busCount')
            ->from(Bus::class, 'b')
            ->groupBy('b.busLayout')
            ->getQuery()
            ->getResult();

        $busCountByLayoutId = [];
        foreach ($busCounts as $row) {
            $busCountByLayoutId[(int) $row['layoutId']] = (int) $row['busCount'];
        }

        return $this->render('admin/platform/bus_layout/index.html.twig', [
            'page'                  => 'bus_layout',
            'layouts_list'          => $layoutsList,
            'bus_count_by_layout'   => $busCountByLayoutId,
            'filter_form'           => $filterForm->createView(),
            'layout_filters'        => [
                'has_active' => $hasFilters,
                'status'     => $statusFilter,
            ],
            'layout_stats'          => [
                'total'    => $activeCount + $inactiveCount,
                'active'   => $activeCount,
                'inactive' => $inactiveCount,
            ],
        ]);
    }

    #[Route('/admin/platform/bus-layout/add', name: 'admin_platform_bus_layout_add', methods: ['GET', 'POST'])]
    public function add(Request $request): Response
    {
        $this->denyAccessUnlessGranted('bus_layout.write');
        $this->actor();

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('bus_layout_add', (string) $request->request->get('_token'))) {
                throw new BadRequestHttpException('Jeton CSRF invalide.');
            }

            $allData = $request->request->all();
            $name = trim((string) ($allData['name'] ?? ''));
            $rows = (int) ($allData['rows'] ?? 0);
            $columns = (int) ($allData['columns'] ?? 0);

            if ('' === $name || $rows < 2 || $columns < 2) {
                $this->addFlash('error', 'Veuillez renseigner un nom valide ainsi que les dimensions (minimum 2x2).');
                return $this->redirectToRoute('admin_platform_bus_layout_add');
            }

            $specialPositions = [];
            $types = $allData['specialPositionType'] ?? [];
            $specRows = $allData['specialPositionRow'] ?? [];
            $specCols = $allData['specialPositionCol'] ?? [];

            foreach ($types as $index => $type) {
                if ('' !== trim((string) $type)) {
                    $specialPositions[] = [
                        'type' => (string) $type,
                        'row'  => (int) ($specRows[$index] ?? 0),
                        'col'  => (int) ($specCols[$index] ?? 0),
                    ];
                }
            }

            $aisles = array_values(array_unique(array_map('intval', $allData['aisles'] ?? [])));
            sort($aisles);

            $busLayout = (new BusLayout())
                ->setName($name)
                ->setCode($this->generateUniqueCode())
                ->setAgency(null)
                ->setRows($rows)
                ->setColumns($columns)
                ->setAisles($aisles)
                ->setSpecialPositions($specialPositions)
                ->setHasBackExtraSeat(isset($allData['backExtraSeat']))
                ->setIsValidated(true);

            $this->em->persist($busLayout);
            $this->em->flush();

            $this->addFlash('success', sprintf('Le gabarit d\'usine « %s » (%s) a été enregistré.', $name, $busLayout->getCode()));
            return $this->redirectToRoute('admin_platform_bus_layout_index');
        }

        return $this->render('admin/platform/bus_layout/add.html.twig', [
            'page' => 'bus_layout',
        ]);
    }

    #[Route('/admin/platform/bus-layouts/{code}/modification', name: 'admin_platform_bus_layout_edit', methods: ['GET', 'POST'])]
    public function edit(
        #[MapEntity(mapping: ['code' => 'code'])] BusLayout $layout,
        Request $request
    ): Response {
        $this->denyAccessUnlessGranted('bus_layout.write');
        $this->actor();

        if (null !== $layout->getAgency()) {
            throw $this->createAccessDeniedException('Ce gabarit appartient à une agence.');
        }

        $dto = new BusLayoutEditData();
        $dto->name = $layout->getName();

        $form = $this->createForm(BusLayoutEditType::class, $dto);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $layout->setName(trim((string) $dto->name));
            $this->em->flush();

            $this->addFlash('success', 'Le libellé commercial du modèle a été mis à jour.');
            return $this->redirectToRoute('admin_platform_bus_layout_index');
        }

        return $this->render('admin/platform/bus_layout/edit.html.twig', [
            'page'   => 'bus_layout',
            'layout' => $layout,
            'form'   => $form->createView(),
        ]);
    }

    #[Route('/admin/platform/bus-layouts/{code}/details', name: 'admin_platform_bus_layout_show', methods: ['GET'])]
    public function show(
        #[MapEntity(mapping: ['code' => 'code'])] BusLayout $layout,
        BusLayoutGridBuilder $busLayoutGridBuilder
    ): Response {
        $this->denyAccessUnlessGranted('bus_layout.view');
        $this->actor();

        if (null !== $layout->getAgency()) {
            throw $this->createAccessDeniedException('Ce gabarit appartient à une agence.');
        }

        $busCount = (int) $this->em->getRepository(Bus::class)->count(['busLayout' => $layout]);

        return $this->render('admin/platform/bus_layout/show.html.twig', [
            'page'      => 'bus_layout',
            'layout'    => $layout,
            'bus_count' => $busCount,
            'seatmap'   => $busLayoutGridBuilder->build($layout->toArray()),
        ]);
    }

    #[Route('/admin/platform/bus-layouts/{code}/toggle/active', name: 'admin_platform_bus_layout_toggle', methods: ['POST'])]
    public function toggleLayout(
        #[MapEntity(mapping: ['code' => 'code'])] BusLayout $layout,
        Request $request
    ): Response {
        $this->denyAccessUnlessGranted('bus_layout.write');
        $this->actor();

        if (null !== $layout->getAgency()) {
            throw $this->createAccessDeniedException('Ce gabarit appartient à une agence.');
        }

        if (!$this->isCsrfTokenValid('bus_layout_toggle_' . $layout->getCode(), (string) $request->request->get('_token'))) {
            throw new BadRequestHttpException('Jeton CSRF invalide.');
        }

        $layout->setIsValidated(!$layout->isValidated());
        $this->em->flush();

        $this->addFlash(
            'success',
            $layout->isValidated() ? 'Le modèle d\'usine a été réactivé.' : 'Le modèle d\'usine a été désactivé.'
        );

        return $this->redirectToRoute('admin_platform_bus_layout_show', ['code' => $layout->getCode()]);
    }
    #[Route('/admin/platform/bus-layouts/{code}/delete', name: 'admin_platform_bus_layout_delete', methods: ['POST'])]
    public function deleteLayout(
        #[MapEntity(mapping: ['code' => 'code'])] BusLayout $layout,
        Request $request
    ): Response {
        $this->denyAccessUnlessGranted('bus_layout.write');
        $this->actor();
        if (null !== $layout->getAgency()) {
            throw $this->createAccessDeniedException('Ce gabarit appartient à une agence.');
        }
        if (!$this->isCsrfTokenValid('bus_layout_delete_' . $layout->getCode(), (string) $request->request->get('_token'))) {
            throw new BadRequestHttpException('Jeton CSRF invalide.');
        }
        $busCount = (int) $this->em->getRepository(Bus::class)->count(['busLayout' => $layout]);
        if ($busCount > 0) {
            $this->addFlash('error', sprintf(
                'Suppression interdite : %d véhicule(s) utilisent déjà le gabarit [%s]. Désactivez-le plutôt.',
                $busCount,
                $layout->getName()
            ));
            return $this->redirectToRoute('admin_platform_bus_layout_show', ['code' => $layout->getCode()]);
        }
        $name = $layout->getName();
        $this->em->remove($layout);
        $this->em->flush();
        $this->addFlash('success', sprintf('Le gabarit d\'usine [%s] a été supprimé définitivement.', $name));
        return $this->redirectToRoute('admin_platform_bus_layout_index');
    }
    private function generateUniqueCode(): string
    {
        $alphabet = 'ABCDEFGHJKMNPQRSTVWXYZ23456789';
        $repo = $this->em->getRepository(BusLayout::class);
        for ($attempt = 0; $attempt < 10; ++$attempt) {
            $code = 'LYT-';
            for ($i = 0; $i < 6; ++$i) {
                $code .= $alphabet[random_int(0, \strlen($alphabet) - 1)];
            }
            if (null === $repo->findOneBy(['code' => $code])) {
                return $code;
            }
        }
        throw new \RuntimeException('Impossible de générer un code gabarit unique.');
    }
}
