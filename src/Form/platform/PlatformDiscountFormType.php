<?php

declare(strict_types=1);

namespace App\Form\platform;

use App\Dto\admin\platform\PlatformDiscountFormData;
use App\Entity\Currency;
use App\Enum\FeeType;
use Doctrine\ORM\EntityRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class PlatformDiscountFormType extends AbstractType
{
    private const INPUT = ['class' => 'admin-bus-layout-add-input'];
    private const SELECT = ['class' => 'admin-bus-layout-add-select'];
    private const LABEL = ['class' => 'admin-bus-layout-add-label'];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, [
                'label'      => 'Nom de la Campagne / Remise *',
                'label_attr' => self::LABEL,
                'attr'       => self::INPUT + ['placeholder' => 'Ex: Offre Lancement -50% (2e mois)'],
            ])
            ->add('type', EnumType::class, [
                'class'        => FeeType::class,
                'label'        => 'Mode de Réduction *',
                'label_attr'   => self::LABEL,
                'choice_label' => static fn(FeeType $t): string => match ($t) {
                    FeeType::Percent => 'Pourcentage (%)',
                    FeeType::Fixed   => 'Montant Fixe ($)',
                },
                'attr'         => self::SELECT,
            ])
            ->add('value', NumberType::class, [
                'label'      => 'Valeur de la Remise *',
                'label_attr' => self::LABEL,
                'scale'      => 2,
                'html5'      => true,
                'attr'       => self::INPUT + ['step' => '0.01', 'min' => '0.01'],
            ])
            ->add('currency', EntityType::class, [
                'class'         => Currency::class,
                'label'         => 'Devise (obligatoire si Montant Fixe)',
                'label_attr'    => self::LABEL,
                'required'      => false,
                'placeholder'   => '-- Aucune (Pourcentage) --',
                'choice_label'  => static fn(Currency $c): string => sprintf('%s - %s', $c->getCode(), $c->getName()),
                'query_builder' => static fn(EntityRepository $er) => $er->createQueryBuilder('c')->orderBy('c.code', 'ASC'),
                'attr'          => self::SELECT,
            ])
            ->add('validFrom', DateType::class, [
                'label'      => 'Date de Début *',
                'label_attr' => self::LABEL,
                'widget'     => 'single_text',
                'input'      => 'datetime_immutable',
                'attr'       => self::INPUT,
            ])
            ->add('validUntil', DateType::class, [
                'label'      => 'Date de Fin (optionnel)',
                'label_attr' => self::LABEL,
                'widget'     => 'single_text',
                'input'      => 'datetime_immutable',
                'required'   => false,
                'attr'       => self::INPUT,
            ])
            ->add('maxUses', IntegerType::class, [
                'label'      => 'Plafond d\'Agences Bénéficiaires (ex: 5)',
                'label_attr' => self::LABEL,
                'required'   => false,
                'attr'       => self::INPUT + ['min' => 1, 'placeholder' => 'Illimité si vide'],
            ])
            ->add('isActive', CheckboxType::class, [
                'label'    => 'Campagne Promotionnelle Active',
                'required' => false,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => PlatformDiscountFormData::class,
        ]);
    }
}
