<?php

declare(strict_types=1);

namespace App\Form\platform;

use App\Entity\User;
use App\Enum\UserType;
use App\Form\RelevanceFilter;
use Doctrine\ORM\EntityRepository;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\UX\Autocomplete\Form\AsEntityAutocompleteField;
use Symfony\UX\Autocomplete\Form\BaseEntityAutocompleteType;

#[AsEntityAutocompleteField]
final class PlatformUserAutocompleteField extends AbstractType
{
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'class'                 => User::class,
            'placeholder'           => 'Rechercher un agent Plateforme (nom, code)...',
            'max_results'           => 20,
            'preload'               => 'focus',
            'attr'                  => ['data-smart-autocomplete' => '1'],
            'filter_query'          => RelevanceFilter::create(['firstname', 'lastname', 'code', 'phone']),
            'security'              => 'IS_AUTHENTICATED_FULLY',
            'tom_select_options'    => [
                'plugins'     => ['dropdown_input'],
                'placeholder' => 'Tapez le nom ou code de l\'agent...',
            ],
            'choice_label'          => static fn(User $u): string => sprintf(
                '%s [%s]',
                $u->getFullName(),
                $u->getCode() ?? '-'
            ),
            'query_builder'         => static fn(EntityRepository $er) => $er->createQueryBuilder('u')
                ->andWhere('u.userType = :platformType')
                ->andWhere('u.isActive = :active')
                ->andWhere('LOWER(u.email) NOT LIKE :bot AND LOWER(u.email) NOT LIKE :sys')
                ->setParameter('platformType', UserType::Platform)
                ->setParameter('active', true)
                ->setParameter('bot', '%bot%')
                ->setParameter('sys', 'system@%')
                ->orderBy('u.firstname', 'ASC'),
            'no_results_found_text' => 'Aucun agent trouvé',
            'no_more_results_text'  => 'Continuez à taper pour affiner...',
        ]);
    }

    public function getParent(): string
    {
        return BaseEntityAutocompleteType::class;
    }
}
