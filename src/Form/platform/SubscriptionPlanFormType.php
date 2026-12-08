<?php

declare(strict_types=1);

namespace App\Form\platform;

use App\Dto\admin\platform\SubscriptionPlanFormData;
use App\Entity\Currency;
use App\Entity\Feature;
use App\Enum\ActiveStatus;
use Doctrine\ORM\EntityRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class SubscriptionPlanFormType extends AbstractType
{
    private const INPUT = ['class' => 'admin-bus-layout-add-input'];
    private const SELECT = ['class' => 'admin-bus-layout-add-select'];
    private const LABEL = ['class' => 'admin-bus-layout-add-label'];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $isEdit = (bool) $options['is_edit'];

        $builder
            ->add('name', TextType::class, [
                'label'      => 'Nom du forfait *',
                'label_attr' => self::LABEL,
                'attr'       => self::INPUT + ['placeholder' => 'Ex: Découverte, Pro Réseau, Entreprise'] + ($isEdit ? ['readonly' => 'readonly'] : []),
            ])
            ->add('durationDays', IntegerType::class, [
                'label'      => 'Durée de validité (en jours) *',
                'label_attr' => self::LABEL,
                'attr'       => self::INPUT + ['min' => 1],
            ])
            ->add('price', NumberType::class, [
                'label'      => 'Tarif Récurrent *',
                'label_attr' => self::LABEL,
                'scale'      => 2,
                'html5'      => true,
                'attr'       => self::INPUT + ['step' => '0.01', 'min' => '0'],
            ])
            ->add('currency', EntityType::class, [
                'class'         => Currency::class,
                'label'         => 'Devise de Facturation SaaS *',
                'label_attr'    => self::LABEL,
                'choice_label'  => static fn(Currency $c): string => sprintf('%s - %s', $c->getCode(), $c->getName()),
                'query_builder' => static fn(EntityRepository $er) => $er->createQueryBuilder('c')->orderBy('c.code', 'ASC'),
                'attr'          => self::SELECT,
            ])
            ->add('maxBranches', IntegerType::class, [
                'label'      => 'Nombre max de gares (vide = Illimité)',
                'label_attr' => self::LABEL,
                'required'   => false,
                'attr'       => self::INPUT + ['placeholder' => 'Illimité', 'min' => 1],
            ])
            ->add('maxBuses', IntegerType::class, [
                'label'      => 'Flotte maximum autorisée (vide = Illimité)',
                'label_attr' => self::LABEL,
                'required'   => false,
                'attr'       => self::INPUT + ['placeholder' => 'Illimité', 'min' => 1],
            ])
            ->add('maxUsers', IntegerType::class, [
                'label'      => 'Utilisateurs max (vide = Illimité)',
                'label_attr' => self::LABEL,
                'required'   => false,
                'attr'       => self::INPUT + ['placeholder' => 'Illimité', 'min' => 1],
            ])
            ->add('promoTrialDays', IntegerType::class, [
                'label'      => 'Jours d\'essai offerts (ex: 30)',
                'label_attr' => self::LABEL,
                'required'   => false,
                'attr'       => self::INPUT + ['placeholder' => 'Aucune promo', 'min' => 1],
            ])
            ->add('promoStartsAt', DateType::class, [
                'label'      => 'Début de la campagne promo',
                'label_attr' => self::LABEL,
                'widget'     => 'single_text',
                'input'      => 'datetime_immutable',
                'required'   => false,
                'attr'       => self::INPUT,
            ])
            ->add('promoEndsAt', DateType::class, [
                'label'      => 'Fin de la campagne promo (ex: +6 mois)',
                'label_attr' => self::LABEL,
                'widget'     => 'single_text',
                'input'      => 'datetime_immutable',
                'required'   => false,
                'attr'       => self::INPUT,
            ])
            ->add('promoMaxAgencies', IntegerType::class, [
                'label'      => 'Plafond agences promo (ex: 5)',
                'label_attr' => self::LABEL,
                'required'   => false,
                'attr'       => self::INPUT + ['placeholder' => 'Illimité', 'min' => 1],
            ])
            ->add('isActive', CheckboxType::class, [
                'label'    => 'Forfait Actif (Disponible pour les agences)',
                'required' => false,
            ])
            ->add('features', EntityType::class, [
                'class'         => Feature::class,
                'choice_label'  => 'name',
                'multiple'      => true,
                'expanded'      => true,
                'required'      => false,
                'query_builder' => static fn(EntityRepository $er) => $er->createQueryBuilder('f')
                    ->andWhere('f.status = :active')
                    ->setParameter('active', ActiveStatus::Active)
                    ->orderBy('f.name', 'ASC'),
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => SubscriptionPlanFormData::class,
            'is_edit'    => false,
        ]);
        $resolver->setAllowedTypes('is_edit', 'bool');
    }
}
