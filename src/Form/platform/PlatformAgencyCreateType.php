<?php

declare(strict_types=1);

namespace App\Form\platform;

use App\Dto\admin\platform\PlatformAgencyCreateData;
use App\Entity\Currency;
use App\Entity\SubscriptionPlan;
use App\Enum\ActiveStatus;
use App\Enum\SubscriptionStatus;
use Doctrine\ORM\EntityRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\CountryType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TelType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class PlatformAgencyCreateType extends AbstractType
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
                'attr'       => self::INPUT + ['placeholder' => 'Ex: TransKin Express'],
            ])
            ->add('email', EmailType::class, [
                'label'      => 'Adresse email officielle compagnie *',
                'label_attr' => self::LABEL,
                'attr'       => self::INPUT + ['placeholder' => 'Ex: contact@transkin.com'],
            ])
            ->add('phone', TelType::class, [
                'label'      => 'Numéro de Téléphone Officiel *',
                'label_attr' => self::LABEL,
                'attr'       => self::INPUT + ['placeholder' => 'Ex: +243 81...'],
            ])
            ->add('address', TextType::class, [
                'label'      => 'Adresse Physique du Siège Social *',
                'label_attr' => self::LABEL,
                'attr'       => self::INPUT + ['placeholder' => 'Ex: Croisement Bd Lumumba / Ndolo, Kinshasa'],
            ])
            ->add('registrationNumber', TextType::class, [
                'label'      => 'Numéro RCCM (Optionnel)',
                'label_attr' => self::LABEL,
                'required'   => false,
                'attr'       => self::INPUT + ['placeholder' => 'Ex: CD/KIN/RCCM/...'],
            ])
            ->add('taxNumber', TextType::class, [
                'label'      => 'Numéro Impôt / NIF (Optionnel)',
                'label_attr' => self::LABEL,
                'required'   => false,
                'attr'       => self::INPUT + ['placeholder' => 'Ex: A09...'],
            ])
            ->add('ownerFirstname', TextType::class, [
                'label'      => 'Prénom du Responsable *',
                'label_attr' => self::LABEL,
                'attr'       => self::INPUT + ['placeholder' => 'Ex: Jean'],
            ])
            ->add('ownerLastname', TextType::class, [
                'label'      => 'Nom du Responsable *',
                'label_attr' => self::LABEL,
                'attr'       => self::INPUT + ['placeholder' => 'Ex: Mukendi'],
            ])
            ->add('ownerEmail', EmailType::class, [
                'label'      => 'Email de connexion Admin Agence *',
                'label_attr' => self::LABEL,
                'attr'       => self::INPUT + ['placeholder' => 'Ex: dg@transkin.com'],
            ])
            ->add('ownerPassword', PasswordType::class, [
                'label'       => 'Mot de passe provisoire *',
                'label_attr'  => self::LABEL,
                'always_empty' => false,
                'attr'        => self::INPUT,
            ])
            ->add('country', CountryType::class, [
                'label'                       => 'Pays d\'Exploitation Principal *',
                'label_attr'                  => self::LABEL,
                'preferred_choices'           => ['CD', 'CG', 'GA', 'AO', 'ZM', 'RW', 'BI', 'UG', 'TZ'],
                'duplicate_preferred_choices' => false,
                'attr'                        => self::SELECT,
            ])
            ->add('city', TextType::class, [
                'label'      => 'Ville du Siège Principal *',
                'label_attr' => self::LABEL,
                'attr'       => self::INPUT,
            ])
            ->add('baseCurrency', EntityType::class, [
                'class'         => Currency::class,
                'label'         => 'Devise de Base Comptable *',
                'label_attr'    => self::LABEL,
                'choice_label'  => static fn(Currency $c): string => sprintf('%s - %s', $c->getCode(), $c->getName()),
                'query_builder' => static fn(EntityRepository $er) => $er->createQueryBuilder('c')->orderBy('c.code', 'ASC'),
                'attr'          => self::SELECT,
            ])
            ->add('plan', EntityType::class, [
                'class'         => SubscriptionPlan::class,
                'label'         => 'Formule Forfait SaaS *',
                'label_attr'    => self::LABEL,
                'choice_label'  => static fn(SubscriptionPlan $p): string => sprintf(
                    '%s — %s %s / %dj%s',
                    $p->getName(),
                    number_format((float) $p->getPrice(), 0, ',', ' '),
                    $p->getCurrency()?->getCode(),
                    $p->getDurationDays(),
                    $p->hasActiveLaunchPromo() ? sprintf(' (Promo %dj gratuits)', $p->getPromoTrialDays()) : ''
                ),
                'query_builder' => static fn(EntityRepository $er) => $er->createQueryBuilder('p')
                    ->andWhere('p.status = :active')
                    ->setParameter('active', ActiveStatus::Active)
                    ->orderBy('p.price', 'ASC'),
                'attr'          => self::SELECT,
            ])
            ->add('subscriptionStatus', ChoiceType::class, [
                'label'      => 'Statut initial de la licence *',
                'label_attr' => self::LABEL,
                'choices'    => [
                    'Activer immédiatement (Payé ou Offert)' => SubscriptionStatus::Active,
                    'En attente de paiement'                 => SubscriptionStatus::Suspended,
                ],
                'attr'       => self::SELECT,
            ])
            ->add('expiredAt', DateType::class, [
                'label'      => 'Date d\'échéance initiale *',
                'label_attr' => self::LABEL,
                'widget'     => 'single_text',
                'input'      => 'datetime_immutable',
                'attr'       => self::INPUT,
            ])
            ->add('isVerified', CheckboxType::class, [
                'label'    => 'Compte Agence Vérifié dès la création',
                'required' => false,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => PlatformAgencyCreateData::class,
        ]);
    }
}
