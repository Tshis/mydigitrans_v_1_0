<?php

declare(strict_types=1);

namespace App\Form\platform;

use App\Entity\Feature;
use App\Form\RelevanceFilter;
use Doctrine\ORM\EntityRepository;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\UX\Autocomplete\Form\AsEntityAutocompleteField;
use Symfony\UX\Autocomplete\Form\BaseEntityAutocompleteType;

#[AsEntityAutocompleteField]
final class FeatureAutocompleteField extends AbstractType
{
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'class'                 => Feature::class,
            'autocomplete'          => true,
            'placeholder'           => '-- Toutes les fonctionnalités --',
            'tom_select_options'    => [
                'plugins'     => ['dropdown_input'],
                'placeholder' => 'Rechercher un module (nom ou code)...',
            ],
            'choice_label'          => static fn(Feature $f): string => sprintf('%s (%s)', $f->getName(), $f->getCode()),
            'preload'      => 'focus',
            'attr'         => ['data-smart-autocomplete' => '1'],
            'filter_query' => RelevanceFilter::create(['name', 'code']),
            // supprimer 'searchable_fields'
            'query_builder'         => static fn(EntityRepository $er) => $er->createQueryBuilder('f')->orderBy('f.name', 'ASC'),
            'no_results_found_text' => 'Aucune fonctionnalité trouvée',
            'no_more_results_text'  => 'Fin des résultats',
        ]);
    }

    public function getParent(): string
    {
        return BaseEntityAutocompleteType::class;
    }
}
