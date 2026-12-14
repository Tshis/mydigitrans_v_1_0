<?php

declare(strict_types=1);

namespace App\Form\platform;

use App\Entity\PlatformDiscount;
use App\Form\RelevanceFilter;
use Doctrine\ORM\EntityRepository;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\UX\Autocomplete\Form\AsEntityAutocompleteField;
use Symfony\UX\Autocomplete\Form\BaseEntityAutocompleteType;

#[AsEntityAutocompleteField]
final class PlatformDiscountAutocompleteField extends AbstractType
{
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'class'                 => PlatformDiscount::class,
            'autocomplete'          => true,
            'placeholder'           => '-- Toutes les campagnes --',
            'tom_select_options'    => [
                'plugins'     => ['dropdown_input'],
                'placeholder' => 'Rechercher une campagne...',
            ],
            'choice_label'          => static fn(PlatformDiscount $d): string => sprintf(
                '%s (%s %s)',
                $d->getName(),
                number_format((float) $d->getValue(), 0, ',', ' '),
                'percent' === $d->getType()->value ? '%' : ($d->getCurrency()?->getCode() ?? 'USD')
            ),
            'preload'      => 'focus',
            'attr'         => ['data-smart-autocomplete' => '1'],
            'filter_query' => RelevanceFilter::create(['name', 'code']),
            // supprimer 'searchable_fields'
            'query_builder'         => static fn(EntityRepository $er) => $er->createQueryBuilder('d')->orderBy('d.id', 'DESC'),
            'no_results_found_text' => 'Aucune campagne trouvée',
            'no_more_results_text'  => 'Fin des résultats',
        ]);
    }

    public function getParent(): string
    {
        return BaseEntityAutocompleteType::class;
    }
}
