<?php

declare(strict_types=1);

namespace App\Form\platform;

use App\Dto\admin\platform\SubscriptionFormData;
use App\Entity\Agency;
use App\Entity\SubscriptionPlan;
use App\Enum\ActiveStatus;
use App\Enum\SubscriptionPaymentMethod;
use Doctrine\ORM\EntityRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class SubscriptionFormType extends AbstractType
{
    private const INPUT = ['class' => 'admin-bus-layout-add-input'];
    private const SELECT = ['class' => 'admin-bus-layout-add-select'];
    private const LABEL = ['class' => 'admin-bus-layout-add-label'];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $isRenewal = (bool) $options['is_renewal'];

        $builder
            ->add('agency', EntityType::class, [
                'class'         => Agency::class,
                'label'         => 'Agence Cible *',
                'label_attr'    => self::LABEL,
                'placeholder'   => '-- Choisir le partenaire exploité --',
                'choice_label'  => static fn(Agency $a): string => sprintf('%s (%s)', $a->getName(), $a->getCountry()),
                'query_builder' => static fn(EntityRepository $er) => $er->createQueryBuilder('a')->orderBy('a.name', 'ASC'),
                'disabled'      => $isRenewal,
                'attr'          => self::SELECT,
            ])
            ->add('plan', EntityType::class, [
                'class'         => SubscriptionPlan::class,
                'label'         => 'Forfait / Niveau de Licence *',
                'label_attr'    => self::LABEL,
                'choice_label'  => static fn(SubscriptionPlan $p): string => sprintf(
                    '%s (%s %s / %dj)',
                    $p->getName(),
                    number_format((float) $p->getPrice(), 2, ',', ' '),
                    $p->getCurrency()?->getCode(),
                    $p->getDurationDays()
                ),
                'query_builder' => static fn(EntityRepository $er) => $er->createQueryBuilder('p')
                    ->andWhere('p.status = :active')
                    ->setParameter('active', ActiveStatus::Active)
                    ->orderBy('p.price', 'ASC'),
                'attr'          => self::SELECT,
            ])
            ->add('startAt', DateType::class, [
                'label'      => 'Date de Prise d\'Effet *',
                'label_attr' => self::LABEL,
                'widget'     => 'single_text',
                'input'      => 'datetime_immutable',
                'attr'       => $isRenewal ? self::INPUT + ['readonly' => 'readonly'] : self::INPUT,
            ])
            ->add('endAt', DateType::class, [
                'label'      => 'Date de Fin de Validité *',
                'label_attr' => self::LABEL,
                'widget'     => 'single_text',
                'input'      => 'datetime_immutable',
                'attr'       => self::INPUT,
            ])
            ->add('price', NumberType::class, [
                'label'      => 'Montant Facturé Perçu ($) *',
                'label_attr' => self::LABEL,
                'scale'      => 2,
                'html5'      => true,
                'attr'       => self::INPUT + ['step' => '0.01', 'min' => '0'],
            ])
            ->add('paymentMethod', EnumType::class, [
                'class'        => SubscriptionPaymentMethod::class,
                'label'        => 'Mode de Règlement Externe *',
                'label_attr'   => self::LABEL,
                'choice_label' => static fn(SubscriptionPaymentMethod $m): string => match ($m->value) {
                    'mobile_money'  => 'Mobile Money (M-Pesa / Orange Money / Airtel)',
                    'bank_transfer' => 'Virement Bancaire',
                    'cash'          => 'Versement Cash Trésorerie',
                    default         => 'Encaissement Manuel / Bureau',
                },
                'attr'         => self::SELECT,
            ])
            ->add('discountId', HiddenType::class, [
                'required' => false,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => SubscriptionFormData::class,
            'is_renewal' => false,
            'csrf_field_name' => '_token',
            'csrf_token_id' => 'platform_subscription_form',
        ]);
        $resolver->setAllowedTypes('is_renewal', 'bool');
    }
}
