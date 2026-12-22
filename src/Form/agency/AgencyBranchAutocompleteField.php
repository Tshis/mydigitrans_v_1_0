<?php

declare(strict_types=1);

namespace App\Form\agency;

use App\Entity\Branch;
use App\Entity\User;
use App\Enum\BranchStatus;
use App\Form\RelevanceFilter;
use Doctrine\ORM\EntityRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\UX\Autocomplete\Form\AsEntityAutocompleteField;
use Symfony\UX\Autocomplete\Form\BaseEntityAutocompleteType;

#[AsEntityAutocompleteField]
final class AgencyBranchAutocompleteField extends AbstractType
{
    public function __construct(
        private readonly Security $security,
    ) {}

    public function configureOptions(OptionsResolver $resolver): void
    {
        $user = $this->security->getUser();
        $agency = $user instanceof User ? $user->getAgency() : null;

        $resolver->setDefaults([
            'class'                 => Branch::class,
            'placeholder'           => '-- Toutes les succursales --',
            'max_results'           => 20,
            'preload'               => 'focus',
            'attr'                  => ['data-smart-autocomplete' => '1'],
            'filter_query'          => RelevanceFilter::create(['name', 'code']),
            'security'              => 'IS_AUTHENTICATED_FULLY',
            'tom_select_options'    => [
                'plugins'     => ['dropdown_input'],
                'placeholder' => 'Rechercher une succursale (nom ou code)...',
            ],
            'choice_label'          => static fn(Branch $b): string => sprintf(
                '%s (%s) — %s',
                $b->getName(),
                $b->getCode(),
                $b->getCity()?->getName() ?? ''
            ),
            'query_builder'         => static function (EntityRepository $er) use ($agency) {
                $qb = $er->createQueryBuilder('b')
                    ->andWhere('b.status <> :closed')
                    ->setParameter('closed', BranchStatus::Closed->value)
                    ->orderBy('b.name', 'ASC');

                if (null !== $agency) {
                    $qb->andWhere('b.agency = :agency')->setParameter('agency', $agency);
                } else {
                    $qb->andWhere('1 = 0');
                }

                return $qb;
            },
            'no_results_found_text' => 'Aucune succursale trouvée',
            'no_more_results_text'  => 'Fin des résultats',
        ]);
    }

    public function getParent(): string
    {
        return BaseEntityAutocompleteType::class;
    }
}
