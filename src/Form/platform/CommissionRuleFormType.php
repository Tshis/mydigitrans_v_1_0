<?php

declare(strict_types=1);

namespace App\Form\platform;

use App\Dto\admin\platform\CommissionRuleFormData;
use App\Enum\CommissionSourceType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class CommissionRuleFormType extends AbstractType
{
    private const INPUT = ['class' => 'admin-bus-layout-add-input'];
    private const SELECT = ['class' => 'admin-bus-layout-add-select'];
    private const LABEL = ['class' => 'admin-bus-layout-add-label'];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, [
                'label'      => 'Intitulé de la Règle *',
                'label_attr' => self::LABEL,
                'attr'       => self::INPUT + ['placeholder' => 'Ex: Apporteurs d\'affaires directs'],
            ])
            ->add('sourceType', EnumType::class, [
                'class'        => CommissionSourceType::class,
                'label'        => 'Source Métier Déclencheuse *',
                'label_attr'   => self::LABEL,
                'choice_label' => static fn(CommissionSourceType $type): string => match ($type->value) {
                    'ticket'       => 'Billet Passager (Ticket)',
                    'shipment'     => 'Fret / Colis (Shipment)',
                    'subscription' => 'Abonnement SaaS (Subscription)',
                    default        => ucfirst($type->value),
                },
                'attr'         => self::SELECT,
            ])
            ->add('level', IntegerType::class, [
                'label'      => 'Palier / Niveau Ciblé  *',
                'label_attr' => self::LABEL,
                'attr'       => self::INPUT + ['min' => 1, 'max' => 10],
            ])
            ->add('maxLevel', IntegerType::class, [
                'label'      => 'Plafond Palier Maximum  *',
                'label_attr' => self::LABEL,
                'attr'       => self::INPUT + ['min' => 1, 'max' => 10],
            ])
            ->add('percentage', NumberType::class, [
                'label'      => 'Pourcentage Distribué (%) *',
                'label_attr' => self::LABEL,
                'scale'      => 2,
                'html5'      => true,
                'attr'       => self::INPUT + ['step' => '0.01', 'min' => '0.01', 'max' => '100'],
            ])
            ->add('description', TextareaType::class, [
                'label'      => 'Notes & Conditions d\'Attribution (Optionnel)',
                'label_attr' => self::LABEL,
                'required'   => false,
                'attr'       => self::INPUT + ['rows' => 3, 'placeholder' => 'Précisez les conditions d\'application de ce palier...'],
            ])
            ->add('isActive', CheckboxType::class, [
                'label'    => 'Règle Active en Production',
                'required' => false,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => CommissionRuleFormData::class,
            'csrf_token_id' => 'platform_commission_rule',
        ]);
    }
}
