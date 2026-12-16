<?php

declare(strict_types=1);

namespace App\Controller\web\admin\platform;

use App\Controller\web\admin\AbstractAdminController;
use App\Dto\admin\platform\CityFormData;
use App\Entity\City;
use App\Enum\ActiveStatus;
use App\Enum\Scope;
use App\Form\platform\CityAutocompleteField;
use App\Form\platform\CityFormType;
use App\Service\ReferenceGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Form\Extension\Core\Type\CountryType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Intl\Countries;
use Symfony\Component\Routing\Attribute\Route;

final class CityController extends AbstractAdminController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ReferenceGenerator $referenceGenerator,
    ) {}

    protected function scope(): Scope
    {
        return Scope::Platform;
    }

    #[Route('/admin/platform/cities', name: 'admin_platform_city_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyAccessUnlessGranted('city.view');
        $this->actor();

        $activeCount = (int) $this->em->getRepository(City::class)->count(['status' => ActiveStatus::Active]);
        $inactiveCount = (int) $this->em->getRepository(City::class)->count(['status' => ActiveStatus::Inactive]);
        $countriesCount = (int) ($this->em->createQueryBuilder()
            ->select('COUNT(DISTINCT c.countryCode)')
            ->from(City::class, 'c')
            ->getQuery()
            ->getSingleScalarResult() ?? 0);

        $filterForm = $this->createFormBuilder(null, ['method' => 'GET', 'csrf_protection' => false])
            ->add('city', CityAutocompleteField::class, [
                'label'    => 'Rechercher une Ville / Escale',
                'required' => false,
            ])
            ->add('countryCode', CountryType::class, [
                'label'              => 'Filtrer par Pays',
                'required'           => false,
                'placeholder'        => '-- Tous les pays --',
                'preferred_choices'  => ['CD', 'CG', 'AO', 'ZM', 'RW', 'BI', 'UG'],
                'autocomplete'       => true,
                'tom_select_options' => ['plugins' => ['dropdown_input']],
            ])
            ->getForm();
        $filterForm->handleRequest($request);

        /** @var City|null $selectedCity */
        $selectedCity = $filterForm->get('city')->getData();
        $selectedCountry = trim((string) ($filterForm->get('countryCode')->getData() ?? ''));
        $statusFilter = trim((string) $request->query->get('status', 'active'));
        $hasFilters = null !== $selectedCity || '' !== $selectedCountry || 'active' !== $statusFilter;

        $qb = $this->em->createQueryBuilder()
            ->select('c')
            ->from(City::class, 'c')
            ->orderBy('c.name', 'ASC')
            ->setMaxResults(20);

        if (null !== $selectedCity) {
            $qb->andWhere('c = :selCity')->setParameter('selCity', $selectedCity);
        } else {
            if ('' !== $selectedCountry) {
                $qb->andWhere('c.countryCode = :cc')->setParameter('cc', strtoupper($selectedCountry));
            } elseif (!$hasFilters) {
                // Par défaut sans filtre, afficher en priorité les villes de RDC (CD)
                $qb->andWhere('c.countryCode = :defaultCc')->setParameter('defaultCc', 'CD');
            }
            if ('active' === $statusFilter) {
                $qb->andWhere('c.status = :st')->setParameter('st', ActiveStatus::Active);
            } elseif ('inactive' === $statusFilter) {
                $qb->andWhere('c.status = :st')->setParameter('st', ActiveStatus::Inactive);
            }
        }


        /** @var list<City> $cities */
        $cities = $qb->getQuery()->getResult();
        $citiesList = [];
        foreach ($cities as $city) {
            $cc = $city->getCountryCode();
            $citiesList[] = [
                'id'           => (int) $city->getId(),
                'code'         => $city->getCode(),
                'name'         => $city->getName(),
                'country_code' => $cc,
                'country_name' => Countries::exists($cc) ? Countries::getName($cc, 'fr') : $cc,
                'region'       => $city->getRegion() ?? '—',
                'latitude'     => $city->getLatitude(),
                'longitude'    => $city->getLongitude(),
                'status'       => $city->getStatus()->value,
                'created_at'   => $city->getCreatedAt(),
            ];
        }

        return $this->render('admin/platform/city/index.html.twig', [
            'page'        => 'city',
            'cities_list' => $citiesList,
            'filter_form' => $filterForm->createView(),
            'filters'     => [
                'has_active' => $hasFilters,
                'status'     => $statusFilter,
            ],
            'stats'       => [
                'total'     => $activeCount + $inactiveCount,
                'active'    => $activeCount,
                'inactive'  => $inactiveCount,
                'countries' => $countriesCount,
            ],
        ]);
    }

    #[Route('/admin/platform/cities/add', name: 'admin_platform_city_add', methods: ['GET', 'POST'])]
    public function add(Request $request): Response
    {
        $this->denyAccessUnlessGranted('city.write');
        $actor = $this->actor();

        $dto = new CityFormData();
        $form = $this->createForm(CityFormType::class, $dto);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $normalized = mb_strtolower(trim((string) $dto->name));
            $exists = $this->em->getRepository(City::class)->findOneBy([
                'countryCode'    => strtoupper($dto->countryCode),
                'normalizedName' => $normalized,
            ]);

            if ($exists instanceof City) {
                $this->addFlash('error', sprintf('La ville [%s] existe déjà pour ce pays (%s).', $exists->getName(), $exists->getCode()));
                return $this->redirectToRoute('admin_platform_city_add');
            }

            $city = (new City())
                ->setCode($this->referenceGenerator->next(City::class, 'code', 'CTY'))
                ->setName((string) $dto->name)
                ->setCountryCode($dto->countryCode)
                ->setRegion($dto->region)
                ->setLatitude(null !== $dto->latitude ? number_format($dto->latitude, 7, '.', '') : null)
                ->setLongitude(null !== $dto->longitude ? number_format($dto->longitude, 7, '.', '') : null)
                ->setStatus($dto->isActive ? ActiveStatus::Active : ActiveStatus::Inactive)
                ->setCreatedBy($actor);

            $this->em->persist($city);
            $this->em->flush();

            $this->addFlash('success', sprintf('La ville [%s] (%s) a été ajoutée au référentiel.', $city->getName(), $city->getCode()));
            return $this->redirectToRoute('admin_platform_city_index');
        }

        return $this->render('admin/platform/city/form.html.twig', [
            'page'    => 'city',
            'is_edit' => false,
            'form'    => $form->createView(),
        ]);
    }

    #[Route('/admin/platform/cities/{id}/edit', name: 'admin_platform_city_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted('city.write');
        $this->actor();

        $city = $this->em->getRepository(City::class)->find($id);
        if (!$city instanceof City) {
            throw $this->createNotFoundException('Ville introuvable.');
        }

        $dto = new CityFormData();
        $dto->name = $city->getName();
        $dto->countryCode = $city->getCountryCode();
        $dto->region = $city->getRegion();
        $dto->latitude = null !== $city->getLatitude() ? (float) $city->getLatitude() : null;
        $dto->longitude = null !== $city->getLongitude() ? (float) $city->getLongitude() : null;
        $dto->isActive = ActiveStatus::Active === $city->getStatus();

        $form = $this->createForm(CityFormType::class, $dto);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $normalized = mb_strtolower(trim((string) $dto->name));
            $duplicate = $this->em->getRepository(City::class)->findOneBy([
                'countryCode'    => strtoupper($dto->countryCode),
                'normalizedName' => $normalized,
            ]);

            if ($duplicate instanceof City && $duplicate->getId() !== $city->getId()) {
                $this->addFlash('error', sprintf('Une autre ville porte déjà le nom [%s] dans ce pays.', $duplicate->getName()));
                return $this->redirectToRoute('admin_platform_city_edit', ['id' => $city->getId()]);
            }

            $city
                ->setName((string) $dto->name)
                ->setCountryCode($dto->countryCode)
                ->setRegion($dto->region)
                ->setLatitude(null !== $dto->latitude ? number_format($dto->latitude, 7, '.', '') : null)
                ->setLongitude(null !== $dto->longitude ? number_format($dto->longitude, 7, '.', '') : null)
                ->setStatus($dto->isActive ? ActiveStatus::Active : ActiveStatus::Inactive);

            $this->em->flush();
            $this->addFlash('success', sprintf('La ville [%s] a été mise à jour.', $city->getName()));

            return $this->redirectToRoute('admin_platform_city_index');
        }

        return $this->render('admin/platform/city/form.html.twig', [
            'page'    => 'city',
            'is_edit' => true,
            'city'    => $city,
            'form'    => $form->createView(),
        ]);
    }

    #[Route('/admin/platform/cities/{id}/toggle', name: 'admin_platform_city_toggle', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function toggle(int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted('city.write');
        $this->actor();
        if (!$this->isCsrfTokenValid('toggle_city_' . $id, (string) $request->request->get('_token'))) {
            throw new BadRequestHttpException('Jeton CSRF invalide.');
        }
        $city = $this->em->getRepository(City::class)->find($id);
        if (!$city instanceof City) {
            throw $this->createNotFoundException('Ville introuvable.');
        }
        $newStatus = ActiveStatus::Active === $city->getStatus() ? ActiveStatus::Inactive : ActiveStatus::Active;
        $city->setStatus($newStatus);
        $this->em->flush();
        $this->addFlash('success', sprintf(
            'La ville [%s] a été %s.',
            $city->getName(),
            ActiveStatus::Active === $newStatus ? 'activée' : 'désactivée'
        ));
        return $this->redirectToRoute('admin_platform_city_index');
    }
}
