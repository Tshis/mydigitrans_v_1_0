<?php

declare(strict_types=1);

namespace App\Form\platform;

use App\Entity\SubscriptionPlan;
use App\Form\RelevanceFilter;
use Doctrine\ORM\EntityRepository;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\UX\Autocomplete\Form\AsEntityAutocompleteField;
use Symfony\UX\Autocomplete\Form\BaseEntityAutocompleteType;

#[AsEntityAutocompleteField]
final class SubscriptionPlanAutocompleteField extends AbstractType
{
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'class'                 => SubscriptionPlan::class,
            'autocomplete'          => true,
            'placeholder'           => '-- Tous les forfaits --',
            'tom_select_options'    => [
                'plugins'     => ['dropdown_input'],
                'placeholder' => 'Rechercher un forfait...',
            ],
            'choice_label'          => static fn(SubscriptionPlan $p): string => sprintf(
                '%s (%s %s / %dj)',
                $p->getName(),
                number_format((float) $p->getPrice(), 0, ',', ' '),
                $p->getCurrency()?->getCode(),
                $p->getDurationDays()
            ),
            'preload'      => 'focus',
            'attr'         => ['data-smart-autocomplete' => '1'],
            'filter_query' => RelevanceFilter::create(['name', 'code']),
            // supprimer 'searchable_fields'
            'query_builder'         => static fn(EntityRepository $er) => $er->createQueryBuilder('p')->orderBy('p.price', 'ASC'),
            'no_results_found_text' => 'Aucun forfait trouvé',
            'no_more_results_text'  => 'Fin des résultats',
        ]);
    }

    public function getParent(): string
    {
        return BaseEntityAutocompleteType::class;
    }
}
