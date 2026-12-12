<?php

declare(strict_types=1);

namespace App\Form\platform;

use App\Dto\admin\platform\CityFormData;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\CountryType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class CityFormType extends AbstractType
{
    private const INPUT = ['class' => 'admin-bus-layout-add-input'];
    private const SELECT = ['class' => 'admin-bus-layout-add-select'];
    private const LABEL = ['class' => 'admin-bus-layout-add-label'];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('countryCode', CountryType::class, [
                'label'              => 'Pays *',
                'label_attr'         => self::LABEL,
                'preferred_choices'  => ['CD', 'CG', 'AO', 'ZM', 'RW', 'BI', 'UG', 'TZ'],
                'tom_select_options' => ['plugins' => ['dropdown_input']],
                'autocomplete'       => true,
                'attr'               => self::SELECT,
            ])
            ->add('region', TextType::class, [
                'label'      => 'Province / Région',
                'label_attr' => self::LABEL,
                'required'   => false,
                'attr'       => self::INPUT + ['placeholder' => 'Ex: Kongo-Central, Haut-Katanga...'],
            ])
            ->add('name', TextType::class, [
                'label'      => 'Nom de la Ville ou Escale *',
                'label_attr' => self::LABEL,
                'attr'       => self::INPUT + ['placeholder' => 'Ex: Kinshasa, Matadi, Kolwezi...'],
            ])
            ->add('latitude', NumberType::class, [
                'label'      => 'Latitude GPS (optionnel)',
                'label_attr' => self::LABEL,
                'required'   => false,
                'scale'      => 7,
                'html5'      => true,
                'attr'       => self::INPUT + ['step' => '0.0000001', 'placeholder' => '-4.3250000'],
            ])
            ->add('longitude', NumberType::class, [
                'label'      => 'Longitude GPS (optionnel)',
                'label_attr' => self::LABEL,
                'required'   => false,
                'scale'      => 7,
                'html5'      => true,
                'attr'       => self::INPUT + ['step' => '0.0000001', 'placeholder' => '15.3222220'],
            ])
            ->add('isActive', CheckboxType::class, [
                'label'    => 'Ville active dans le réseau',
                'required' => false,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => CityFormData::class,
        ]);
    }
}
