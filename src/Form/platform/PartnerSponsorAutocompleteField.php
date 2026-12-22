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
final class PartnerSponsorAutocompleteField extends AbstractType
{
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'class'                 => User::class,
            'placeholder'           => '-- Aucun Sponsor (Racine de la Plateforme) --',
            'max_results'           => 20,
            'preload'               => 'focus',
            'attr'                  => ['data-smart-autocomplete' => '1'],
            'filter_query'          => RelevanceFilter::create(['firstname', 'lastname', 'referralToken', 'code', 'phone']),
            'security'              => 'IS_AUTHENTICATED_FULLY',
            'tom_select_options'    => [
                'plugins'     => ['dropdown_input'],
                'placeholder' => 'Rechercher un parrain (nom, code parrainage)...',
            ],
            'choice_label'          => static fn(User $u): string => sprintf(
                '%s (%s)',
                $u->getFullName(),
                $u->getReferralToken() ?? $u->getCode() ?? '-'
            ),
            'query_builder'         => static fn(EntityRepository $er) => $er->createQueryBuilder('u')
                ->andWhere('u.userType = :partnerType')
                ->andWhere('u.isActive = :active')
                ->setParameter('partnerType', UserType::Partner)
                ->setParameter('active', true)
                ->orderBy('u.firstname', 'ASC'),
            'no_results_found_text' => 'Aucun parrain trouvé',
            'no_more_results_text'  => 'Fin des résultats',
        ]);
    }

    public function getParent(): string
    {
        return BaseEntityAutocompleteType::class;
    }
}
