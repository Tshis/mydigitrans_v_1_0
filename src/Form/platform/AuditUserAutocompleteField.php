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
final class AuditUserAutocompleteField extends AbstractType
{
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'class'                 => User::class,
            'placeholder'           => '-- Tous les opérateurs (Plateforme & Agences) --',
            'max_results'           => 25,
            'preload'               => 'focus',
            'attr'                  => ['data-smart-autocomplete' => '1'],
            'filter_query'          => RelevanceFilter::create(['firstname', 'lastname', 'code', 'email']),
            'security'              => 'IS_AUTHENTICATED_FULLY',
            'tom_select_options'    => [
                'plugins'     => ['dropdown_input'],
                'placeholder' => 'Rechercher un opérateur (nom, code)...',
            ],
            'choice_label'          => static function (User $u): string {
                $scopeLabel = UserType::Platform === $u->getUserType()
                    ? 'Plateforme'
                    : ($u->getAgency()?->getName() ?? 'Agence');

                return sprintf('%s [%s — %s]', $u->getFullName(), $u->getCode() ?? '-', $scopeLabel);
            },
            'query_builder'         => static fn(EntityRepository $er) => $er->createQueryBuilder('u')
                ->leftJoin('u.agency', 'a')
                ->andWhere('u.userType IN (:types)')
                ->andWhere('LOWER(u.email) NOT LIKE :bot AND LOWER(u.email) NOT LIKE :sys')
                ->setParameter('types', [UserType::Platform, UserType::Agency])
                ->setParameter('bot', '%bot%')
                ->setParameter('sys', 'system@%')
                ->orderBy('u.firstname', 'ASC'),
            'no_results_found_text' => 'Aucun opérateur trouvé',
            'no_more_results_text'  => 'Continuez à taper pour affiner...',
        ]);
    }

    public function getParent(): string
    {
        return BaseEntityAutocompleteType::class;
    }
}
