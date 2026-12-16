<?php

declare(strict_types=1);

namespace App\Form\platform;

use App\Entity\Invoice;
use App\Form\RelevanceFilter;
use Doctrine\ORM\EntityRepository;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\UX\Autocomplete\Form\AsEntityAutocompleteField;
use Symfony\UX\Autocomplete\Form\BaseEntityAutocompleteType;

#[AsEntityAutocompleteField]
final class PendingInvoiceAutocompleteField extends AbstractType
{
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'class'                 => Invoice::class,
            'placeholder'           => 'Rechercher une facture impayée (N° facture)...',
            'max_results'           => 20,
            'preload'               => 'focus',
            'attr'                  => ['data-smart-autocomplete' => '1'],
            'filter_query'          => RelevanceFilter::create(['invoiceNumber']),
            'security'              => 'IS_AUTHENTICATED_FULLY',
            'tom_select_options'    => [
                'plugins'     => ['dropdown_input'],
                'placeholder' => 'Tapez le numéro de facture (INV-...)...',
            ],
            'choice_label'          => static fn(Invoice $inv): string => sprintf(
                '%s — %s (Reste dû : %s %s)',
                $inv->getInvoiceNumber(),
                $inv->getAgency()?->getName() ?? 'Agence',
                number_format((float) $inv->getBalanceDue(), 2, ',', ' '),
                $inv->getCurrency()?->getCode() ?? 'USD'
            ),
            'query_builder'         => static fn(EntityRepository $er) => $er->createQueryBuilder('i')
                ->join('i.agency', 'a')
                ->andWhere('i.balanceDue > 0')
                ->orderBy('i.issuedAt', 'DESC'),
            'no_results_found_text' => 'Aucune facture impayée trouvée',
            'no_more_results_text'  => 'Continuez à taper pour affiner...',
        ]);
    }

    public function getParent(): string
    {
        return BaseEntityAutocompleteType::class;
    }
}
