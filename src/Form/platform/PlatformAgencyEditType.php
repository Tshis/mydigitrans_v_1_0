<?php

declare(strict_types=1);

namespace App\Form\platform;

use App\Dto\admin\platform\PlatformAgencyEditData;
use App\Entity\SubscriptionPlan;
use App\Enum\ActiveStatus;
use Doctrine\ORM\EntityRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\TelType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class PlatformAgencyEditType extends AbstractType
{
    private const INPUT = ['class' => 'admin-bus-layout-add-input'];
    private const SELECT = ['class' => 'admin-bus-layout-add-select'];
    private const LABEL = ['class' => 'admin-bus-layout-add-label'];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, [
                'label'      => 'Raison Sociale / Nom commercial *',
                'label_attr' => self::LABEL,
                'attr'       => self::INPUT,
            ])
            ->add('email', EmailType::class, [
                'label'      => 'Adresse email officielle *',
                'label_attr' => self::LABEL,
                'attr'       => self::INPUT,
            ])
            ->add('phone', TelType::class, [
                'label'      => 'Numéro de Téléphone Officiel *',
                'label_attr' => self::LABEL,
                'attr'       => self::INPUT,
            ])
            ->add('address', TextType::class, [
                'label'      => 'Adresse Physique du Siège Social *',
                'label_attr' => self::LABEL,
                'attr'       => self::INPUT,
            ])
            ->add('registrationNumber', TextType::class, [
                'label'      => 'Numéro de Registre de Commerce (RCCM)',
                'label_attr' => self::LABEL,
                'required'   => false,
                'attr'       => self::INPUT + ['placeholder' => 'Ex: RCCM-KIN-...'],
            ])
            ->add('taxNumber', TextType::class, [
                'label'      => 'Numéro d\'Identification Fiscale (NIF)',
                'label_attr' => self::LABEL,
                'required'   => false,
                'attr'       => self::INPUT + ['placeholder' => 'Ex: ID-NAT-...'],
            ])
            ->add('plan', EntityType::class, [
                'class'         => SubscriptionPlan::class,
                'label'         => 'Formule Forfait Active *',
                'label_attr'    => self::LABEL,
                'required'      => false,
                'placeholder'   => '-- Aucun forfait --',
                'choice_label'  => static fn(SubscriptionPlan $p): string => sprintf(
                    '%s (%s %s / %dj)',
                    $p->getName(),
                    number_format((float) $p->getPrice(), 0, ',', ' '),
                    $p->getCurrency()?->getCode(),
                    $p->getDurationDays()
                ),
                'query_builder' => static fn(EntityRepository $er) => $er->createQueryBuilder('p')
                    ->andWhere('p.status = :active')
                    ->setParameter('active', ActiveStatus::Active)
                    ->orderBy('p.price', 'ASC'),
                'attr'          => self::SELECT,
            ])
            ->add('expiredAt', DateType::class, [
                'label'      => 'Date d\'Échéance du Contrat *',
                'label_attr' => self::LABEL,
                'widget'     => 'single_text',
                'input'      => 'datetime_immutable',
                'required'   => false,
                'attr'       => self::INPUT,
            ])
            ->add('isVerified', CheckboxType::class, [
                'label'    => 'Compte Agence Vérifié',
                'required' => false,
            ])
            ->add('isActive', CheckboxType::class, [
                'label'    => 'Accès Réseau Actif',
                'required' => false,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'    => PlatformAgencyEditData::class,
            'csrf_token_id' => 'platform_agency_edit',
        ]);
    }
}
