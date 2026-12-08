<?php

declare(strict_types=1);

namespace App\Form\platform;

use App\Dto\admin\platform\FeatureFormData;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class FeatureFormType extends AbstractType
{
    private const INPUT = ['class' => 'admin-bus-layout-add-input'];
    private const LABEL = ['class' => 'admin-bus-layout-add-label'];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $isEdit = (bool) $options['is_edit'];

        $builder
            ->add('code', TextType::class, [
                'label'      => 'Code Technique Unique *',
                'label_attr' => self::LABEL,
                'attr'       => self::INPUT + ['placeholder' => 'Ex: shipment_module'] + ($isEdit ? ['readonly' => 'readonly'] : []),
            ])
            ->add('name', TextType::class, [
                'label'      => 'Nom du Module *',
                'label_attr' => self::LABEL,
                'attr'       => self::INPUT + ['placeholder' => 'Ex: Gestion des Colis & Fret'],
            ])
            ->add('description', TextareaType::class, [
                'label'      => 'Description Fonctionnelle',
                'label_attr' => self::LABEL,
                'required'   => false,
                'attr'       => self::INPUT + ['rows' => 3],
            ])
            ->add('isActive', CheckboxType::class, [
                'label'    => 'Module Actif dans le Catalogue',
                'required' => false,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => FeatureFormData::class,
            'is_edit'    => false,
        ]);
        $resolver->setAllowedTypes('is_edit', 'bool');
    }
}
