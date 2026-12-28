<?php

declare(strict_types=1);

namespace App\Form\agency;

use App\Dto\admin\agency\TripPlanningData;
use App\Entity\Agency;
use App\Entity\Branch;
use App\Entity\Bus;
use App\Entity\BusMaintenance;
use App\Entity\Route;
use App\Entity\User;
use App\Entity\UserRole;
use App\Enum\BranchStatus;
use App\Enum\BusStatus;
use App\Enum\MaintenanceStatus;
use App\Enum\UserType;
use App\Service\TripPlanningService;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\TimeType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class TripPlanningType extends AbstractType
{
    private const LABEL = ['class' => 'admin-bus-layout-add-label'];
    private const TOM_SELECT = ['plugins' => ['dropdown_input']];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var Agency $agency */
        $agency = $options['agency'];

        $drivers = static fn(EntityRepository $er): QueryBuilder => $er->createQueryBuilder('u')
            ->andWhere('u.agency = :agency')
            ->andWhere('u.userType = :type')
            ->andWhere('u.isActive = :yes')
            ->andWhere(sprintf(
                'EXISTS (SELECT ur.id FROM %s ur JOIN ur.role dr WHERE ur.user = u AND dr.code = :driverRole AND ur.revokedAt IS NULL)',
                UserRole::class,
            ))
            ->setParameter('agency', $agency)
            ->setParameter('type', UserType::Agency->value)
            ->setParameter('yes', true)
            ->setParameter('driverRole', TripPlanningService::DRIVER_ROLE_CODE)
            ->orderBy('u.lastname', 'ASC')
            ->addOrderBy('u.firstname', 'ASC');

        $openedBranches = static fn(EntityRepository $er): QueryBuilder => $er->createQueryBuilder('br')
            ->andWhere('br.agency = :agency')
            ->andWhere('br.status = :opened')
            ->setParameter('agency', $agency)
            ->setParameter('opened', BranchStatus::Opened->value)
            ->join('br.city', 'bc')->orderBy('bc.name', 'ASC')
            ->addOrderBy('br.name', 'ASC');

        $builder
            ->add('route_id', EntityType::class, [
                'property_path'      => 'route',
                'class'              => Route::class,
                'label'              => 'Ligne / Route Réseau',
                'label_attr'         => self::LABEL,
                'placeholder'        => '-- Choisir la ligne --',
                'autocomplete'       => true,
                'tom_select_options' => self::TOM_SELECT,
                'choice_label'       => static fn(Route $r): string => $r->getCode() . ' : ' . $r->getName(),
                'query_builder'      => static fn(EntityRepository $er): QueryBuilder => $er->createQueryBuilder('r')
                    ->andWhere('r.agency = :agency')
                    ->andWhere('r.isAvailable = :yes')
                    ->setParameter('agency', $agency)
                    ->setParameter('yes', true)
                    ->orderBy('r.name', 'ASC'),

            ])
            ->add('bus_id', EntityType::class, [
                'property_path'      => 'bus',
                'class'              => Bus::class,
                'label'              => 'Bus Assigné',
                'label_attr'         => self::LABEL,
                'placeholder'        => '-- Choisir un véhicule --',
                'autocomplete'       => true,
                'tom_select_options' => self::TOM_SELECT,
                'choice_label'       => static fn(Bus $b): string => $b->getPlateNumber() . ' — ' . trim($b->getBrand() . ' ' . $b->getModel())
                    . ($b->getBusLayout() ? ' · ' . $b->getBusLayout()->getName() : ''),
                'query_builder'      => static fn(EntityRepository $er): QueryBuilder => $er->createQueryBuilder('b')
                    ->andWhere('b.agency = :agency')
                    ->andWhere('b.status = :active')
                    ->andWhere(sprintf('NOT EXISTS (SELECT m.id FROM %s m WHERE m.bus = b AND m.status = :broken)', BusMaintenance::class))
                    ->setParameter('agency', $agency)
                    ->setParameter('active', BusStatus::Active->value)
                    ->setParameter('broken', MaintenanceStatus::Broken->value)
                    ->orderBy('b.plateNumber', 'ASC'),

            ])
            ->add('driver_id', EntityType::class, [
                'property_path'      => 'driver',
                'class'              => User::class,
                'label'              => 'Chauffeur Titulaire',
                'label_attr'         => self::LABEL,
                'placeholder'        => '-- Sélectionner le conducteur --',
                'autocomplete'       => true,
                'tom_select_options' => self::TOM_SELECT,
                'choice_label'       => static fn(User $u): string => $u->getFullName(),
                'query_builder'      => $drivers,

            ])
            ->add('codriver_id', EntityType::class, [
                'property_path'      => 'coDriver',
                'class'              => User::class,
                'label'              => 'Convoyeur / Co-Chauffeur',
                'label_attr'         => self::LABEL,
                'required'           => false,
                'placeholder'        => '-- Aucun convoyeur --',
                'autocomplete'       => true,
                'tom_select_options' => self::TOM_SELECT,
                'choice_label'       => static fn(User $u): string => $u->getFullName(),
                'query_builder'      => $drivers,

            ])
            ->add('departureBranch', EntityType::class, [
                'class'              => Branch::class,
                'label'              => 'Gare d\'Embarquement (Départ)',
                'label_attr'         => self::LABEL,
                'required'           => false,
                'placeholder'        => '-- Toute gare de la ville de départ --',
                'autocomplete'       => true,
                'tom_select_options' => self::TOM_SELECT,
                'choice_label'       => static fn(Branch $br): string => sprintf('%s (%s)', $br->getName(), $br->getCity()?->getName() ?? ''),
                'query_builder'      => $openedBranches,

            ])
            ->add('arrivalBranch', EntityType::class, [
                'class'              => Branch::class,
                'label'              => 'Gare de Débarquement (Arrivée finale)',
                'label_attr'         => self::LABEL,
                'required'           => false,
                'placeholder'        => '-- Terminus standard de la ville d\'arrivée --',
                'autocomplete'       => true,
                'tom_select_options' => self::TOM_SELECT,
                'choice_label'       => static fn(Branch $br): string => sprintf('%s (%s)', $br->getName(), $br->getCity()?->getName() ?? ''),
                'query_builder'      => $openedBranches,

            ])
            ->add('departureDate', DateType::class, [
                'label'      => 'Date de Départ',
                'label_attr' => self::LABEL,
                'widget'     => 'single_text',
                'input'      => 'datetime_immutable',
                'attr'       => ['class' => 'matrix-input', 'min' => (new \DateTimeImmutable('today'))->format('Y-m-d')],
            ])
            ->add('departureTime', TimeType::class, [
                'label'      => 'Heure de Départ',
                'label_attr' => self::LABEL,
                'widget'     => 'single_text',
                'input'      => 'datetime_immutable',
                'attr'       => ['class' => 'matrix-input'],
            ])
            ->add('arrivalDate', DateType::class, [
                'label'      => 'Date d\'Arrivée Estimée',
                'label_attr' => self::LABEL,
                'widget'     => 'single_text',
                'input'      => 'datetime_immutable',
                'attr'       => ['class' => 'matrix-input', 'min' => (new \DateTimeImmutable('today'))->format('Y-m-d')],
            ])
            ->add('arrivalTime', TimeType::class, [
                'label'      => 'Heure d\'Arrivée Estimée',
                'label_attr' => self::LABEL,
                'widget'     => 'single_text',
                'input'      => 'datetime_immutable',
                'attr'       => ['class' => 'matrix-input'],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver
            ->setRequired('agency')
            ->setAllowedTypes('agency', Agency::class)
            ->setDefaults([
                'data_class'         => TripPlanningData::class,
                'csrf_protection'    => false,
                'allow_extra_fields' => true,
            ]);
    }

    public function getBlockPrefix(): string
    {
        return '';
    }
}
