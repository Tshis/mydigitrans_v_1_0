<?php

declare(strict_types=1);

namespace App\Form\platform;

use App\Dto\admin\platform\CurrencyFormData;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class CurrencyFormType extends AbstractType
{
    private const INPUT = ['class' => 'admin-bus-layout-add-input'];
    private const LABEL = ['class' => 'admin-bus-layout-add-label'];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $isEdit = (bool) $options['is_edit'];

        $builder
            ->add('code', TextType::class, [
                'label'      => 'Code ISO International *',
                'label_attr' => self::LABEL,
                'disabled'   => $isEdit,
                'attr'       => self::INPUT + [
                    'class'       => 'admin-bus-layout-add-input monospace text-uppercase',
                    'placeholder' => 'Ex: USD, CDF, XAF, ZMW',
                    'maxlength'   => 10,
                ],
            ])
            ->add('name', TextType::class, [
                'label'      => 'Nom Complet de la Monnaie *',
                'label_attr' => self::LABEL,
                'attr'       => self::INPUT + [
                    'placeholder' => 'Ex: Dollar Américain, Franc Congolais',
                    'maxlength'   => 100,
                ],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'    => CurrencyFormData::class,
            'is_edit'       => false,
            'csrf_token_id' => 'platform_currency_form',
        ]);
        $resolver->setAllowedTypes('is_edit', 'bool');
    }
}
