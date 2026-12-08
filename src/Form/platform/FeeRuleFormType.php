<?php

declare(strict_types=1);

namespace App\Form\platform;

use App\Dto\admin\platform\FeeRuleFormData;
use App\Entity\Agency;
use App\Entity\Currency;
use App\Enum\FeeType;
use App\Enum\FeeSourceType;
use Doctrine\ORM\EntityRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class FeeRuleFormType extends AbstractType
{
    private const INPUT = ['class' => 'admin-bus-layout-add-input'];
    private const SELECT = ['class' => 'admin-bus-layout-add-select'];
    private const LABEL = ['class' => 'admin-bus-layout-add-label'];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('sourceType', EnumType::class, [
                'class'        => FeeSourceType::class,
                'label'        => 'Source Déclencheuse *',
                'label_attr'   => self::LABEL,
                'choice_label' => static fn(FeeSourceType $s): string => match ($s->value) {
                    'reservation' => 'Billet Passager (reservation)',
                    'shipment'    => 'Colis / Fret (shipment)',
                    default       => $s->value,
                },
                'attr'         => self::SELECT,
            ])
            ->add('feeType', EnumType::class, [
                'class'        => FeeType::class,
                'label'        => 'Type de Prélèvement *',
                'label_attr'   => self::LABEL,
                'choice_label' => static fn(FeeType $t): string => match ($t->value) {
                    'fixed'   => 'Montant Fixe (ex: 1,00 $)',
                    'percent' => 'Pourcentage (%)',
                    default   => $t->value,
                },
                'attr'         => self::SELECT,
            ])
            ->add('value', NumberType::class, [
                'label'      => 'Valeur Numérique du Prélèvement *',
                'label_attr' => self::LABEL,
                'scale'      => 2,
                'html5'      => true,
                'attr'       => self::INPUT + ['step' => '0.01', 'min' => '0.01'],
            ])
            ->add('currency', EntityType::class, [
                'class'         => Currency::class,
                'label'         => 'Devise Affectée (optionnel si Pourcentage)',
                'label_attr'    => self::LABEL,
                'required'      => false,
                'placeholder'   => '-- Aucune (Pourcentage) --',
                'choice_label'  => static fn(Currency $c): string => sprintf('%s - %s', $c->getCode(), $c->getName()),
                'query_builder' => static fn(EntityRepository $er) => $er->createQueryBuilder('c')->orderBy('c.code', 'ASC'),
                'attr'          => self::SELECT,
            ])
            ->add('agency', EntityType::class, [
                'class'         => Agency::class,
                'label'         => 'Agence Spécifique d\'Exception (vide = Règle Générale)',
                'label_attr'    => self::LABEL,
                'required'      => false,
                'placeholder'   => '-- Appliquer à tout le réseau (Générale) --',
                'choice_label'  => static fn(Agency $a): string => sprintf('%s (%s)', $a->getName(), $a->getCode()),
                'query_builder' => static fn(EntityRepository $er) => $er->createQueryBuilder('a')->orderBy('a.name', 'ASC'),
                'attr'          => self::SELECT,
            ])
            ->add('isActive', CheckboxType::class, [
                'label'    => 'Règle Active sur le Réseau',
                'required' => false,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => FeeRuleFormData::class,
        ]);
    }
}
