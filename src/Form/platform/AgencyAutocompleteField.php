<?php

declare(strict_types=1);

namespace App\Form\platform;

use App\Entity\Agency;
use App\Form\RelevanceFilter;
use Doctrine\ORM\EntityRepository;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\UX\Autocomplete\Form\AsEntityAutocompleteField;
use Symfony\UX\Autocomplete\Form\BaseEntityAutocompleteType;

#[AsEntityAutocompleteField]
final class AgencyAutocompleteField extends AbstractType
{
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'class'                 => Agency::class,
            'autocomplete'          => true,
            'placeholder'           => '-- Toutes les agences --',
            'preload'      => 'focus',
            'attr'         => ['data-smart-autocomplete' => '1'],
            'filter_query' => RelevanceFilter::create(['name', 'code']),
            // supprimer 'searchable_fields'
            'tom_select_options'    => [
                'plugins'     => ['dropdown_input'],
                'placeholder' => 'Rechercher une agence (nom ou code)...',
            ],
            'choice_label'          => static fn(Agency $a): string => sprintf('%s (%s)', $a->getName(), $a->getCode()),
            'query_builder'         => static fn(EntityRepository $er) => $er->createQueryBuilder('a')->orderBy('a.name', 'ASC'),
            'no_results_found_text' => 'Aucune agence trouvée',
            'no_more_results_text'  => 'Fin des résultats',
        ]);
    }

    public function getParent(): string
    {
        return BaseEntityAutocompleteType::class;
    }
}
