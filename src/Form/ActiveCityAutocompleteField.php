<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\City;
use App\Enum\ActiveStatus;
use Doctrine\ORM\EntityRepository;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Intl\Countries;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\UX\Autocomplete\Form\AsEntityAutocompleteField;
use Symfony\UX\Autocomplete\Form\BaseEntityAutocompleteType;

#[AsEntityAutocompleteField]
final class ActiveCityAutocompleteField extends AbstractType
{
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'class'                 => City::class,
            'placeholder'           => 'Choisir une ville (ex: Kinshasa, Matadi)...',
            'max_results'           => 20,
            'preload'               => 'focus',
            'attr'                  => ['data-smart-autocomplete' => '1'],
            'filter_query'          => RelevanceFilter::create(['name', 'normalizedName', 'region']),
            'security'              => 'PUBLIC_ACCESS',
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
            'query_builder'         => static fn(EntityRepository $er) => $er->createQueryBuilder('c')
                ->andWhere('c.status = :active')
                ->setParameter('active', ActiveStatus::Active)
                ->orderBy('c.name', 'ASC'),
            'no_results_found_text' => 'Aucune ville trouvée dans le catalogue',
            'no_more_results_text'  => 'Continuez à taper pour affiner...',
        ]);
    }

    public function getParent(): string
    {
        return BaseEntityAutocompleteType::class;
    }
}
