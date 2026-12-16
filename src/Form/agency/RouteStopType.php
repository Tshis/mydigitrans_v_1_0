<?php

declare(strict_types=1);

namespace App\Form\agency;

use App\Dto\admin\agency\RouteStopData;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class RouteStopType extends AbstractType
{
    private const PREFERRED_COUNTRIES = ['CD', 'CG', 'AO', 'ZM', 'UG', 'RW', 'BI', 'TZ'];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('city', \App\Form\ActiveCityAutocompleteField::class, [
                'label' => 'Ville d\'Escale *',
            ])
            ->add('distance', NumberType::class, [
                'label' => 'Distance (Km)',
                'scale' => 2,
                'attr'  => [
                    'placeholder' => '150',
                    'step'        => '0.01',
                ],
            ])
            ->add('duration', TextType::class, [
                'label' => 'Durée',
                'attr'  => [
                    'placeholder' => '2h15',
                ],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => RouteStopData::class,
        ]);
    }
}
