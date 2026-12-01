<?php

declare(strict_types=1);

namespace App\Form\agency;

use App\Entity\Agency;
use App\Enum\FeeType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\GreaterThanOrEqual;
use Symfony\Component\Validator\Constraints\NotBlank;

final class AgencySettingsType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $baseCurrencyCode = (string) ($options['base_currency_code'] ?? 'CDF');

        $builder
            ->add('name', TextType::class, [
                'label'       => 'Nom commercial de l\'agence *',
                'constraints' => [new NotBlank()],
                'attr'        => ['class' => 'input-refined'],
            ])
            ->add('phone', TextType::class, [
                'label'       => 'Téléphone principal *',
                'constraints' => [new NotBlank()],
                'attr'        => ['class' => 'input-refined'],
            ])
            ->add('address', TextType::class, [
                'label'       => 'Adresse du siège *',
                'constraints' => [new NotBlank()],
                'attr'        => ['class' => 'input-refined'],
            ])
            ->add('registrationNumber', TextType::class, [
                'label'    => 'RCCM / N° Enregistrement',
                'required' => false,
                'attr'     => ['class' => 'input-refined'],
            ])
            ->add('taxNumber', TextType::class, [
                'label'    => 'Numéro Impôt / ID Nat',
                'required' => false,
                'attr'     => ['class' => 'input-refined'],
            ])
            ->add('logoFile', FileType::class, [
                'label'       => 'Logo officiel (PNG, JPG ou WEBP, max 2 Mo)',
                'mapped'      => false,
                'required'    => false,
                'attr'        => ['class' => 'input-refined', 'accept' => 'image/png,image/jpeg,image/webp'],
                'constraints' => [
                    new File(
                        maxSize: '2M',
                        mimeTypes: ['image/png', 'image/jpeg', 'image/webp'],
                        mimeTypesMessage: 'Veuillez téléverser une image valide (PNG, JPG ou WEBP).'
                    ),
                ],
            ])
            ->add('cancellationFeeType', EnumType::class, [
                'class'        => FeeType::class,
                'label'        => 'Mode de calcul de la pénalité d\'annulation *',
                'choice_label' => static fn(FeeType $type): string => match ($type) {
                    FeeType::Percent => 'Pourcentage (%) sur le prix du billet',
                    FeeType::Fixed   => sprintf('Montant fixe en devise de base (%s)', $baseCurrencyCode),
                },
                'attr'         => ['class' => 'input-refined'],
            ])
            ->add('cancellationFeeValue', NumberType::class, [
                'label'       => 'Valeur de la pénalité (0 = remboursement intégral) *',
                'scale'       => 2,
                'html5'       => true,
                'constraints' => [new GreaterThanOrEqual(0)],
                'attr'        => [
                    'class' => 'input-refined',
                    'step'  => '0.01',
                    'min'   => '0',
                ],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'         => Agency::class,
            'base_currency_code' => 'CDF',
        ]);
    }
}
