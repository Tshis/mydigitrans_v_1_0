<?php

declare(strict_types=1);

namespace App\Form\platform;

use App\Dto\admin\platform\CommissionPayoutFormData;
use App\Entity\Currency;
use Doctrine\ORM\EntityRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class CommissionPayoutFormType extends AbstractType
{
    private const SELECT = ['class' => 'admin-bus-layout-add-select'];
    private const LABEL = ['class' => 'admin-bus-layout-add-label'];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('user', CommissionUserAutocompleteField::class, [
                'label'      => 'Bénéficiaire (Apporteur / Parrain) *',
                'label_attr' => self::LABEL,
            ])
            ->add('currency', EntityType::class, [
                'class'         => Currency::class,
                'label'         => 'Devise du Règlement (Verrouillée)',
                'label_attr'    => self::LABEL,
                'choice_label'  => static fn(Currency $c): string => sprintf('%s — %s', $c->getCode(), $c->getName()),
                'query_builder' => static fn(EntityRepository $er) => $er->createQueryBuilder('c')
                    ->andWhere('c.code = :usd')
                    ->setParameter('usd', 'USD'),
                'attr'          => self::SELECT,
            ])


            ->add('method', ChoiceType::class, [
                'label'      => 'Canal / Méthode de Paiement *',
                'label_attr' => self::LABEL,
                'choices'    => [
                    'Mobile Money (M-Pesa / Orange / Airtel)' => 'Mobile Money',
                    'Espèces / Guichet Central'               => 'Cash',
                    'Virement Bancaire'                       => 'Bank',
                ],
                'attr'       => self::SELECT,
            ]);
    }



    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'    => CommissionPayoutFormData::class,
            'csrf_token_id' => 'platform_commission_payout',
        ]);
    }
}
