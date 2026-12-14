<?php

declare(strict_types=1);

namespace App\Form\platform;

use App\Entity\BusLayout;
use App\Form\RelevanceFilter;
use Doctrine\ORM\EntityRepository;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\UX\Autocomplete\Form\AsEntityAutocompleteField;
use Symfony\UX\Autocomplete\Form\BaseEntityAutocompleteType;

#[AsEntityAutocompleteField]
final class BusLayoutAutocompleteField extends AbstractType
{
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'class'                 => BusLayout::class,
            'autocomplete'          => true,
            'placeholder'           => '-- Tous les gabarits d\'usine --',
            'tom_select_options'    => [
                'plugins'     => ['dropdown_input'],
                'placeholder' => 'Rechercher un gabarit (nom ou code)...',
            ],
            'choice_label'          => static fn(BusLayout $l): string => sprintf('%s (%s)', $l->getName(), $l->getCode()),
            'preload'      => 'focus',
            'attr'         => ['data-smart-autocomplete' => '1'],
            'filter_query' => RelevanceFilter::create(['name', 'code']),
            // supprimer 'searchable_fields'
            'query_builder'         => static fn(EntityRepository $er) => $er->createQueryBuilder('l')
                ->andWhere('l.agency IS NULL')
                ->orderBy('l.name', 'ASC'),
            'no_results_found_text' => 'Aucun gabarit trouvé',
            'no_more_results_text'  => 'Fin des résultats',
        ]);
    }

    public function getParent(): string
    {
        return BaseEntityAutocompleteType::class;
    }
}
