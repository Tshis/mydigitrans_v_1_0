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
final class CommissionUserAutocompleteField extends AbstractType
{
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'class'                 => User::class,
            'placeholder'           => 'Tapez le nom, code ou téléphone de l\'apporteur...',
            'max_results'           => 15,
            'preload'      => 'focus',
            'attr'         => ['data-smart-autocomplete' => '1'],
            'filter_query' => RelevanceFilter::create(['name', 'code']),
            // supprimer 'searchable_fields'
            'security'              => 'IS_AUTHENTICATED_FULLY',
            'tom_select_options'    => [
                'plugins'     => ['dropdown_input'],
                'placeholder' => 'Tapez le nom ou code de l\'apporteur...',
                'preload'     => false,
            ],
            'choice_label'          => static fn(User $u): string => sprintf(
                '%s [%s] — %s',
                $u->getFullName(),
                $u->getCode() ?? '-',
                $u->getPhone() ?? $u->getEmail()
            ),
            'query_builder'         => static fn(EntityRepository $er) => $er->createQueryBuilder('u')
                ->andWhere('u.isActive = :active')
                ->andWhere('u.userType = :partnerType')
                ->setParameter('active', true)
                ->setParameter('partnerType', UserType::Partner)
                ->orderBy('u.firstname', 'ASC'),
            'no_results_found_text' => 'Aucun apporteur trouvé',
            'no_more_results_text'  => 'Continuez à taper pour affiner...',
        ]);
    }

    public function getParent(): string
    {
        return BaseEntityAutocompleteType::class;
    }
}
