<?php

declare(strict_types=1);

namespace App\Controller\web\admin\platform;

use App\Controller\web\admin\AbstractAdminController;
use App\Dto\admin\platform\CurrencyFormData;
use App\Entity\Currency;
use App\Enum\Scope;
use App\Form\platform\CurrencyFormType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class CurrencyController extends AbstractAdminController
{
    public function __construct(
        private readonly EntityManagerInterface $em
    ) {}

    protected function scope(): Scope
    {
        return Scope::Platform;
    }

    #[Route('/admin/platform/currencies', name: 'admin_platform_currency_index', methods: ['GET'])]
    public function index(): Response
    {
        $this->denyAccessUnlessGranted('cash.view');
        $this->actor();

        /** @var list<Currency> $currencies */
        $currencies = $this->em->createQueryBuilder()
            ->select('c', 'u')
            ->from(Currency::class, 'c')
            ->leftJoin('c.createdBy', 'u')
            ->orderBy('c.code', 'ASC')
            ->getQuery()
            ->getResult();

        $currenciesList = [];
        foreach ($currencies as $currency) {
            $currenciesList[] = [
                'entity'     => $currency,
                'can_delete' => !$this->isCurrencyInUse($currency),
            ];
        }

        return $this->render('admin/platform/currency/index.html.twig', [
            'page'            => 'currency',
            'currencies_list' => $currenciesList,
        ]);
    }

    #[Route('/admin/platform/currencies/add', name: 'admin_platform_currency_add', methods: ['GET', 'POST'])]
    public function add(Request $request): Response
    {
        $this->denyAccessUnlessGranted('cash.write');
        $actor = $this->actor();

        $dto = new CurrencyFormData();
        $form = $this->createForm(CurrencyFormType::class, $dto, ['is_edit' => false]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $code = strtoupper(trim((string) $dto->code));
            $name = trim((string) $dto->name);

            $existing = $this->em->getRepository(Currency::class)->findOneBy(['code' => $code]);
            if ($existing instanceof Currency) {
                $this->addFlash('error', sprintf('La devise [%s] existe déjà dans le système.', $code));
                return $this->redirectToRoute('admin_platform_currency_add');
            }

            $currency = (new Currency())
                ->setCode($code)
                ->setName($name)
                ->setCreatedBy($actor);

            $this->em->persist($currency);
            $this->em->flush();

            $this->addFlash('success', sprintf('La devise [%s] a été implantée avec succès dans le catalogue.', $code));
            return $this->redirectToRoute('admin_platform_currency_index');
        }

        return $this->render('admin/platform/currency/form.html.twig', [
            'page'    => 'currency',
            'is_edit' => false,
            'form'    => $form->createView(),
        ]);
    }

    #[Route('/admin/platform/currencies/{code}/edit', name: 'admin_platform_currency_edit', methods: ['GET', 'POST'])]
    public function edit(
        #[MapEntity(mapping: ['code' => 'code'])] Currency $currency,
        Request $request
    ): Response {
        $this->denyAccessUnlessGranted('cash.write');
        $this->actor();

        $dto = new CurrencyFormData();
        $dto->code = $currency->getCode();
        $dto->name = $currency->getName();

        $form = $this->createForm(CurrencyFormType::class, $dto, ['is_edit' => true]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $currency->setName(trim((string) $dto->name));
            $this->em->flush();

            $this->addFlash('success', sprintf('Les spécifications de la devise [%s] ont été mises à jour.', $currency->getCode()));
            return $this->redirectToRoute('admin_platform_currency_index');
        }

        return $this->render('admin/platform/currency/form.html.twig', [
            'page'     => 'currency',
            'is_edit'  => true,
            'currency' => $currency,
            'form'     => $form->createView(),
        ]);
    }

    #[Route('/admin/platform/currencies/{code}/delete', name: 'admin_platform_currency_delete', methods: ['POST'])]
    public function delete(
        #[MapEntity(mapping: ['code' => 'code'])] Currency $currency,
        Request $request
    ): Response {
        $this->denyAccessUnlessGranted('cash.write');
        $this->actor();

        if (!$this->isCsrfTokenValid('delete_currency_' . $currency->getCode(), (string) $request->request->get('_token'))) {
            throw new BadRequestHttpException('Jeton CSRF invalide.');
        }

        if ($this->isCurrencyInUse($currency)) {
            $this->addFlash('error', sprintf(
                'Suppression interdite : la devise [%s] est déjà référencée dans des forfaits, agences, factures ou commissions.',
                $currency->getCode()
            ));
            return $this->redirectToRoute('admin_platform_currency_index');
        }

        $code = (string) $currency->getCode();
        $this->em->remove($currency);
        $this->em->flush();

        $this->addFlash('success', sprintf('La devise [%s] a été supprimée définitivement.', $code));
        return $this->redirectToRoute('admin_platform_currency_index');
    }

    private function isCurrencyInUse(Currency $currency): bool
    {
        if ('USD' === strtoupper((string) $currency->getCode())) {
            return true;
        }

        foreach ($this->em->getMetadataFactory()->getAllMetadata() as $metadata) {
            if ($metadata->isMappedSuperclass || $metadata->isEmbeddedClass) {
                continue;
            }

            foreach ($metadata->associationMappings as $field => $mapping) {
                if ($mapping->targetEntity === Currency::class && $metadata->isSingleValuedAssociation($field)) {
                    $count = (int) $this->em->createQueryBuilder()
                        ->select('COUNT(e)')
                        ->from($metadata->getName(), 'e')
                        ->andWhere(sprintf('e.%s = :currency', $field))
                        ->setParameter('currency', $currency)
                        ->getQuery()
                        ->getSingleScalarResult();

                    if ($count > 0) {
                        return true;
                    }
                }
            }
        }

        return false;
    }
}
