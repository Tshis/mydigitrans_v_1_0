<?php

declare(strict_types=1);

namespace App\Form\platform;

use App\Entity\City;
use App\Form\RelevanceFilter;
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
            'security'           => 'IS_AUTHENTICATED_FULLY',
            'preload'     => 'focus',
            'attr'        => ['data-smart-autocomplete' => '1'],
            'max_results' => 30,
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
            'filter_query' => RelevanceFilter::create(['name', 'code']),
        ]);
    }

    public function getParent(): string
    {
        return BaseEntityAutocompleteType::class;
    }
}
