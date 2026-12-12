<?php

declare(strict_types=1);

namespace App\Form\platform;

use App\Entity\City;
use App\Enum\ActiveStatus;
use Doctrine\ORM\EntityRepository;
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
            'class'                 => City::class,
            'autocomplete'          => true,
            'placeholder'           => 'Rechercher une ville ou escale...',
            'tom_select_options'    => [
                'plugins'     => ['dropdown_input'],
                'placeholder' => 'Tapez le nom de la ville...',
            ],
            'choice_label'          => static function (City $c): string {
                $country = Countries::exists($c->getCountryCode())
                    ? Countries::getName($c->getCountryCode(), 'fr')
                    : $c->getCountryCode();
                $region = $c->getRegion() ? sprintf(' (%s)', $c->getRegion()) : '';

                return sprintf('%s%s — %s', $c->getName(), $region, $country);
            },
            'searchable_fields'     => ['name', 'region', 'code'],
            'query_builder'         => static fn(EntityRepository $er) => $er->createQueryBuilder('c')
                ->andWhere('c.status = :active')
                ->setParameter('active', ActiveStatus::Active)
                ->orderBy('c.name', 'ASC'),
            'no_results_found_text' => 'Aucune ville trouvée',
            'no_more_results_text'  => 'Fin des résultats',
        ]);
    }

    public function getParent(): string
    {
        return BaseEntityAutocompleteType::class;
    }
}
