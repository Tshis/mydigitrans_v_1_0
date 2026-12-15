<?php

declare(strict_types=1);

namespace App\Form\platform;

use App\Dto\admin\platform\PlatformExpenseFormData;
use App\Entity\PlatformBranch;
use App\Enum\PlatformBranchStatus;
use Doctrine\ORM\EntityRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class PlatformExpenseFormType extends AbstractType
{
    private const INPUT = ['class' => 'admin-bus-layout-add-input'];
    private const SELECT = ['class' => 'admin-bus-layout-add-select'];
    private const LABEL = ['class' => 'admin-bus-layout-add-label'];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('platformBranch', EntityType::class, [
                'class'         => PlatformBranch::class,
                'label'         => 'Succursale / Direction Imputée *',
                'label_attr'    => self::LABEL,
                'choice_label'  => static fn(PlatformBranch $b): string => sprintf('%s (%s)', $b->getName(), $b->getCity()),
                'query_builder' => static fn(EntityRepository $er) => $er->createQueryBuilder('b')
                    ->andWhere('b.status = :active')
                    ->setParameter('active', PlatformBranchStatus::Active)
                    ->orderBy('b.name', 'ASC'),
                'attr'          => self::SELECT,
            ])
            ->add('name', TextType::class, [
                'label'      => 'Intitulé / Nature de la Dépense *',
                'label_attr' => self::LABEL,
                'attr'       => self::INPUT + ['placeholder' => 'Ex: Hébergement serveurs, Loyer Bureau'],
            ])
            ->add('amount', NumberType::class, [
                'label'      => 'Montant à Décaisser ($) *',
                'label_attr' => self::LABEL,
                'scale'      => 2,
                'html5'      => true,
                'attr'       => self::INPUT + ['step' => '0.01', 'min' => '0.01', 'placeholder' => '0.00'],
            ])
            ->add('description', TextType::class, [
                'label'      => 'Description Explicative Détaillée *',
                'label_attr' => self::LABEL,
                'attr'       => self::INPUT + ['placeholder' => 'Ex: Paiement facture mensuelle Cloud infrastructure'],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'    => PlatformExpenseFormData::class,
            'csrf_token_id' => 'platform_finance_expense',
        ]);
    }
}
