<?php

declare(strict_types=1);

namespace App\Form\platform;

use App\Entity\City;
use App\Enum\ActiveStatus;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Intl\Countries;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\UX\Autocomplete\Form\AsEntityAutocompleteField;
use Symfony\UX\Autocomplete\Form\BaseEntityAutocompleteType;

#[AsEntityAutocompleteField]
final class CityAutocompleteField extends AbstractType
{
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'class'              => City::class,
            'placeholder'        => 'Rechercher une ville (ex: Matadi, Kinshasa)...',
            'max_results'        => 15,
            'security'           => 'IS_AUTHENTICATED_FULLY',
            'preload'     => 'focus',
            'attr'        => ['data-city-autocomplete' => '1'],
            'tom_select_options' => [
                'plugins'     => ['dropdown_input'],
                'placeholder' => 'Tapez le nom de la ville...',
            ],
            'choice_label'       => static function (City $c): string {
                $country = Countries::exists($c->getCountryCode())
                    ? Countries::getName($c->getCountryCode(), 'fr')
                    : $c->getCountryCode();
                $region = $c->getRegion() ? sprintf(' (%s)', $c->getRegion()) : '';

                return sprintf('%s%s — %s [%s]', $c->getName(), $region, $country, $c->getCode());
            },
            //'filter_query' => RelevanceFilter::create(['name', 'code']),
            'filter_query' => static function (QueryBuilder $qb, string $query, EntityRepository $repo): void {
                $alias = $qb->getRootAliases()[0];
                $query = mb_strtolower(trim($query));

                if ('' === $query) {
                    // Suggestions au focus : villes actives, RDC d'abord
                    $qb->andWhere($alias . '.status = :active')
                        ->setParameter('active', ActiveStatus::Active)
                        ->addSelect(sprintf("CASE WHEN %s.countryCode = 'CD' THEN 0 ELSE 1 END AS HIDDEN countryRank", $alias))
                        ->orderBy('countryRank', 'ASC')
                        ->addOrderBy($alias . '.name', 'ASC');
                    return;
                }

                $qb->andWhere(sprintf('LOWER(%1$s.name) LIKE :q OR LOWER(%1$s.code) LIKE :q', $alias))
                    ->setParameter('q', '%' . $query . '%')
                    ->setParameter('exact', $query)
                    ->setParameter('starts', $query . '%')
                    ->addSelect(sprintf(
                        'CASE WHEN LOWER(%1$s.name) = :exact THEN 0
                      WHEN LOWER(%1$s.name) LIKE :starts THEN 1
                      ELSE 2 END AS HIDDEN relevance',
                        $alias
                    ))
                    ->orderBy('relevance', 'ASC')
                    ->addOrderBy($alias . '.name', 'ASC');
            },
        ]);
    }

    public function getParent(): string
    {
        return BaseEntityAutocompleteType::class;
    }
}
