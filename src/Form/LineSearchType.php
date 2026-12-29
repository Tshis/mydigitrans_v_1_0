<?php

declare(strict_types=1);

namespace App\Form;

use App\Dto\public\line\LineSearchData;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class LineSearchType extends AbstractType
{
    public function __construct(private readonly UrlGeneratorInterface $urlGenerator) {}

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('departure', ActiveCityAutocompleteField::class, [
                'label'              => 'Ville de départ',
                'placeholder'        => '-- Ville de départ --',
                'tom_select_options' => [
                    'plugins'          => ['dropdown_input'],
                    'allowEmptyOption' => true,
                    'placeholder'      => '-- Ville de départ --',
                ],
            ])
            ->add('arrival', ActiveCityAutocompleteField::class, [
                'label'              => 'Ville de destination',
                'placeholder'        => '-- Ville de destination --',
                'tom_select_options' => [
                    'plugins'          => ['dropdown_input'],
                    'allowEmptyOption' => true,
                    'placeholder'      => '-- Ville de destination --',
                ],
            ])
            ->add('date', DateType::class, [
                'label' => false,
                'required' => false,
                'widget' => 'single_text',
                'input' => 'datetime_immutable',
                'attr' => [
                    'min' => (new \DateTimeImmutable('today'))->format('Y-m-d'),
                ],
            ])
            ->add('passengers', IntegerType::class, [
                'label' => false,
                'required' => false,
                'empty_data' => '1',
                'attr' => [
                    'placeholder' => 'Nombre de passagers',
                    'min' => 1,
                    'max' => LineSearchData::MAX_PASSENGERS,
                    'style' => 'width:20rem',
                ],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => LineSearchData::class,
            'action' => $this->urlGenerator->generate('public_lines_results'),
            'method' => 'GET',
            'csrf_protection' => false,
        ]);
    }

    public function getBlockPrefix(): string
    {
        return '';
    }
}
