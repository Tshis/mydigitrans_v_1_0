<?php

declare(strict_types=1);

namespace App\Form\platform;

use App\Dto\admin\platform\PlatformDepositFormData;
use App\Enum\PlatformOperationType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class PlatformDepositFormType extends AbstractType
{
    private const INPUT = ['class' => 'admin-bus-layout-add-input'];
    private const SELECT = ['class' => 'admin-bus-layout-add-select'];
    private const LABEL = ['class' => 'admin-bus-layout-add-label'];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('operationType', ChoiceType::class, [
                'label'      => 'Nature de l\'Encaissement *',
                'label_attr' => self::LABEL,
                'choices'    => [
                    'Paiement Abonnement SaaS (subscription_payment)' => PlatformOperationType::SubscriptionPayment,
                    'Régularisation Positive de Caisse (adjustment)'  => PlatformOperationType::Adjustment,
                ],
                'attr'       => self::SELECT,
            ])
            ->add('invoice', PendingInvoiceAutocompleteField::class, [
                'label'      => 'Facture Liée (obligatoire si Abonnement SaaS)',
                'label_attr' => self::LABEL,
                'required'   => false,
            ])
            ->add('amount', NumberType::class, [
                'label'      => 'Montant Réel Encaissé ($) *',
                'label_attr' => self::LABEL,
                'scale'      => 2,
                'html5'      => true,
                'attr'       => self::INPUT + ['step' => '0.01', 'min' => '0.01', 'placeholder' => '0.00'],
            ])
            ->add('description', TextType::class, [
                'label'      => 'Libellé / Note de Caisse *',
                'label_attr' => self::LABEL,
                'attr'       => self::INPUT + ['placeholder' => 'Ex: Encaissement espèce licence Octobre TransKin'],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'    => PlatformDepositFormData::class,
            'csrf_token_id' => 'platform_finance_deposit',
        ]);
    }
}
