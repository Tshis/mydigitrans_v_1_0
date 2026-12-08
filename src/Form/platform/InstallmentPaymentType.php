<?php

declare(strict_types=1);

namespace App\Form\platform;

use App\Dto\admin\platform\InstallmentPaymentData;
use App\Enum\SubscriptionPaymentMethod;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class InstallmentPaymentType extends AbstractType
{
    private const INPUT = ['class' => 'admin-bus-layout-add-input'];
    private const SELECT = ['class' => 'admin-bus-layout-add-select'];
    private const LABEL = ['class' => 'admin-bus-layout-add-label'];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('amount', NumberType::class, [
                'label'      => 'Montant Encaissé *',
                'label_attr' => self::LABEL,
                'scale'      => 2,
                'html5'      => true,
                'attr'       => self::INPUT + ['step' => '0.01', 'min' => '0.01'],
            ])
            ->add('paymentMethod', EnumType::class, [
                'class'        => SubscriptionPaymentMethod::class,
                'label'        => 'Mode de Règlement *',
                'label_attr'   => self::LABEL,
                'choice_label' => static fn(SubscriptionPaymentMethod $m): string => match ($m->value) {
                    'mobile_money'  => 'Mobile Money (M-Pesa / Orange / Airtel)',
                    'bank_transfer' => 'Virement Bancaire',
                    'cash'          => 'Versement Cash',
                    default         => 'Encaissement Manuel / Bureau',
                },
                'attr'         => self::SELECT,
            ])
            ->add('startAt', \Symfony\Component\Form\Extension\Core\Type\DateType::class, [
                'label'      => 'Date de début d\'activation (si soldé)',
                'label_attr' => self::LABEL,
                'widget'     => 'single_text',
                'input'      => 'datetime_immutable',
                'required'   => false,
                'attr'       => self::INPUT,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => InstallmentPaymentData::class,
        ]);
    }
}
