<?php

declare(strict_types=1);

namespace App\Form\platform;

use App\Dto\admin\platform\PartnerFormData;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TelType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotBlank;

final class PartnerFormType extends AbstractType
{
    private const INPUT = ['class' => 'admin-bus-layout-add-input'];
    private const LABEL = ['class' => 'admin-bus-layout-add-label'];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $isEdit = (bool) $options['is_edit'];

        $builder
            ->add('parent', PartnerSponsorAutocompleteField::class, [
                'label'      => 'Sponsor Direct / Supérieur (Optionnel)',
                'label_attr' => self::LABEL,
                'required'   => false,
            ])
            ->add('firstname', TextType::class, [
                'label'      => 'Prénom du Partenaire *',
                'label_attr' => self::LABEL,
                'attr'       => self::INPUT + ['placeholder' => 'Ex: Dieudonné'],
            ])
            ->add('lastname', TextType::class, [
                'label'      => 'Nom de famille *',
                'label_attr' => self::LABEL,
                'attr'       => self::INPUT + ['placeholder' => 'Ex: Ilunga'],
            ])
            ->add('email', EmailType::class, [
                'label'      => 'Adresse Email Officielle *',
                'label_attr' => self::LABEL,
                'attr'       => self::INPUT + ['placeholder' => 'Ex: contact@apporteur.com'],
            ])
            ->add('phone', TelType::class, [
                'label'      => 'Téléphone Mobile *',
                'label_attr' => self::LABEL,
                'attr'       => self::INPUT + ['placeholder' => 'Ex: +243 812 345 678'],
            ])
            ->add('password', PasswordType::class, [
                'label'       => $isEdit ? 'Nouveau mot de passe (laisser vide pour conserver)' : 'Mot de passe initial *',
                'label_attr'  => self::LABEL,
                'required'    => !$isEdit,
                'constraints' => $isEdit ? [] : [new NotBlank(message: 'Le mot de passe initial est obligatoire.')],
                'attr'        => self::INPUT + ['placeholder' => '••••••••'],
            ])
            ->add('isActive', CheckboxType::class, [
                'label'    => 'Compte partenaire actif (autorisé à percevoir des commissions)',
                'required' => false,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'    => PartnerFormData::class,
            'is_edit'       => false,
            'csrf_token_id' => 'platform_partner_form',
        ]);
        $resolver->setAllowedTypes('is_edit', 'bool');
    }
}
