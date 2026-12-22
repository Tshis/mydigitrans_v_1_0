<?php

declare(strict_types=1);

namespace App\Form\agency;

use App\Entity\Route;
use App\Entity\User;
use App\Form\RelevanceFilter;
use Doctrine\ORM\EntityRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\UX\Autocomplete\Form\AsEntityAutocompleteField;
use Symfony\UX\Autocomplete\Form\BaseEntityAutocompleteType;

#[AsEntityAutocompleteField]
final class AgencyRouteAutocompleteField extends AbstractType
{
    public function __construct(
        private readonly Security $security,
    ) {}

    public function configureOptions(OptionsResolver $resolver): void
    {
        $user = $this->security->getUser();
        $agency = $user instanceof User ? $user->getAgency() : null;

        $resolver->setDefaults([
            'class'                 => Route::class,
            'placeholder'           => '-- Toutes les lignes commerciales --',
            'max_results'           => 20,
            'preload'               => 'focus',
            'attr'                  => ['data-smart-autocomplete' => '1'],
            'filter_query'          => RelevanceFilter::create(['name', 'code']),
            'security'              => 'IS_AUTHENTICATED_FULLY',
            'tom_select_options'    => [
                'plugins'     => ['dropdown_input'],
                'placeholder' => 'Rechercher une ligne (nom ou code)...',
            ],
            'choice_label'          => static fn(Route $r): string => sprintf('%s (%s)', $r->getName(), $r->getCode()),
            'query_builder'         => static function (EntityRepository $er) use ($agency) {
                $qb = $er->createQueryBuilder('r')->orderBy('r.name', 'ASC');
                if (null !== $agency) {
                    $qb->andWhere('r.agency = :agency')->setParameter('agency', $agency);
                } else {
                    $qb->andWhere('1 = 0');
                }

                return $qb;
            },
            'no_results_found_text' => 'Aucune ligne trouvée',
            'no_more_results_text'  => 'Fin des résultats',
        ]);
    }

    public function getParent(): string
    {
        return BaseEntityAutocompleteType::class;
    }
}
