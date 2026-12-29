<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\BusLayout;
use App\Service\SystemActor;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:platform:seed-bus-layouts',
    description: 'Initialise les 10 gabarits universels de bus fréquemment utilisés en RDC.',
)]
final class PlatformSeedBusLayoutsCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SystemActor $systemActor
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Initialisation des 10 Gabarits Universels de Bus');

        $robot = $this->systemActor->get();
        $io->text(sprintf('✓ Traçabilité signée par l\'acteur : <info>%s</info>', $robot->getEmail()));

        $io->section('Déploiement des structures matricielles');

        $layoutsCatalog = [
            [
                // Rangée 1 (driver/aisle/door) + 12 rangées x 4 + 1 siège arrière (col 3) - 2 cases (door r7c4, wc r8c4) = 47 + 3 = 50 places
                'name' => '2-2 · 50 places · 2 portières · Avec WC',
                'code' => 'LYT-22-50P-2D-WC',
                'rows' => 13,
                'columns' => 4,
                'aisles' => ['2'],
                'hasBackExtraSeat' => true,
                'specialPositions' => [
                    ['type' => 'driver', 'row' => 1, 'col' => 1],
                    ['type' => 'aisle',  'row' => 1, 'col' => 2],
                    ['type' => 'aisle',  'row' => 1, 'col' => 3],
                    ['type' => 'door',   'row' => 1, 'col' => 4],
                    ['type' => 'door',   'row' => 7, 'col' => 4],
                    ['type' => 'wc',     'row' => 8, 'col' => 4],
                ],
            ],
            [
                // Rangée 1 + 13 rangées x 3 + 1 siège arrière (col 3) - 2 cases (door r7c3, wc r8c3) = 38 places
                'name' => '2-1 · 38 places · 2 portières · Avec WC (VIP)',
                'code' => 'LYT-21-38P-2D-WC',
                'rows' => 14,
                'columns' => 3,
                'aisles' => ['2'],
                'hasBackExtraSeat' => true,
                'specialPositions' => [
                    ['type' => 'driver', 'row' => 1, 'col' => 1],
                    ['type' => 'aisle',  'row' => 1, 'col' => 2],
                    ['type' => 'door',   'row' => 1, 'col' => 3],
                    ['type' => 'door',   'row' => 7, 'col' => 3],
                    ['type' => 'wc',     'row' => 8, 'col' => 3],
                ],
            ],
            [
                // Rangée 1 + 11 rangées x 4 + 1 siège arrière (col 3) - 2 cases (door r6c4, wc r7c4) = 43 places (+2 col 3 r6/r7 = 45 places)
                'name' => '2-2 · 45 places · 2 portières · Avec WC',
                'code' => 'LYT-22-45P-2D-WC',
                'rows' => 12,
                'columns' => 4,
                'aisles' => ['2'],
                'hasBackExtraSeat' => true,
                'specialPositions' => [
                    ['type' => 'driver', 'row' => 1, 'col' => 1],
                    ['type' => 'aisle',  'row' => 1, 'col' => 2],
                    ['type' => 'aisle',  'row' => 1, 'col' => 3],
                    ['type' => 'door',   'row' => 1, 'col' => 4],
                    ['type' => 'door',   'row' => 6, 'col' => 4],
                    ['type' => 'wc',     'row' => 7, 'col' => 4],
                ],
            ],
            [
                // Rangée 1 + 14 rangées x 4 + 1 siège arrière - 2 cases (door r8c3, door r8c4) = 55 places
                'name' => '2-2 · 55 places · 2 portières · Sans WC',
                'code' => 'LYT-22-55P-2D',
                'rows' => 15,
                'columns' => 4,
                'aisles' => ['2'],
                'hasBackExtraSeat' => true,
                'specialPositions' => [
                    ['type' => 'driver', 'row' => 1, 'col' => 1],
                    ['type' => 'aisle',  'row' => 1, 'col' => 2],
                    ['type' => 'aisle',  'row' => 1, 'col' => 3],
                    ['type' => 'door',   'row' => 1, 'col' => 4],
                    ['type' => 'door',   'row' => 8, 'col' => 4],
                ],
            ],
            [
                // Rangée 1 + 13 rangées x 5 + 1 siège arrière - 2 cases (door r7c4, door r7c5) = 65 places
                'name' => '3-2 · 65 places · 2 portières · Sans WC',
                'code' => 'LYT-32-65P-2D',
                'rows' => 14,
                'columns' => 5,
                'aisles' => ['3'],
                'hasBackExtraSeat' => true,
                'specialPositions' => [
                    ['type' => 'driver', 'row' => 1, 'col' => 1],
                    ['type' => 'aisle',  'row' => 1, 'col' => 2],
                    ['type' => 'aisle',  'row' => 1, 'col' => 3],
                    ['type' => 'aisle',  'row' => 1, 'col' => 4],
                    ['type' => 'door',   'row' => 1, 'col' => 5],
                    ['type' => 'door',   'row' => 7, 'col' => 5],
                ],
            ],
            [
                // Rangée 1 + 7 rangées x 4 + 1 siège arrière = 29 places
                'name' => '2-2 · 29 places · 1 portière · Sans WC',
                'code' => 'LYT-22-29P-1D',
                'rows' => 8,
                'columns' => 4,
                'aisles' => ['2'],
                'hasBackExtraSeat' => true,
                'specialPositions' => [
                    ['type' => 'driver', 'row' => 1, 'col' => 1],
                    ['type' => 'aisle',  'row' => 1, 'col' => 2],
                    ['type' => 'aisle',  'row' => 1, 'col' => 3],
                    ['type' => 'door',   'row' => 1, 'col' => 4],
                ],
            ],
            [
                // Rangée 1 + 6 rangées x 4 (sans siège arrière) = 24 places
                'name' => '2-2 · 24 places · 1 portière · Sans WC',
                'code' => 'LYT-22-24P-1D',
                'rows' => 7,
                'columns' => 4,
                'aisles' => ['2'],
                'hasBackExtraSeat' => false,
                'specialPositions' => [
                    ['type' => 'driver', 'row' => 1, 'col' => 1],
                    ['type' => 'aisle',  'row' => 1, 'col' => 2],
                    ['type' => 'aisle',  'row' => 1, 'col' => 3],
                    ['type' => 'door',   'row' => 1, 'col' => 4],
                ],
            ],
            [
                // Rangée 1 + 7 rangées x 3 + 1 siège arrière = 22 places
                'name' => '2-1 · 22 places · 1 portière · Sans WC',
                'code' => 'LYT-21-22P-1D',
                'rows' => 8,
                'columns' => 3,
                'aisles' => ['2'],
                'hasBackExtraSeat' => true,
                'specialPositions' => [
                    ['type' => 'driver', 'row' => 1, 'col' => 1],
                    ['type' => 'aisle',  'row' => 1, 'col' => 2],
                    ['type' => 'door',   'row' => 1, 'col' => 3],
                ],
            ],
            [
                // Rangée 1 (1 passager avant) + 3 rangées x 4 + 1 siège arrière = 14 + 1 = 15 places
                'name' => '2-2 · 15 places · 1 portière · Sans WC',
                'code' => 'LYT-22-15P-1D',
                'rows' => 5,
                'columns' => 4,
                'aisles' => ['2'],
                'hasBackExtraSeat' => false,
                'specialPositions' => [
                    ['type' => 'driver', 'row' => 1, 'col' => 1],
                    ['type' => 'aisle',  'row' => 1, 'col' => 2],
                    ['type' => 'door',   'row' => 1, 'col' => 4],
                ],
            ],
            [
                // Rangée 1 (1 passager avant) + 3 rangées x 2 = 7 places
                'name' => '1-1 · 7 places · 2 portières · Sans WC',
                'code' => 'LYT-11-7P-2D',
                'rows' => 4,
                'columns' => 2,
                'aisles' => ['1'],
                'hasBackExtraSeat' => false,
                'specialPositions' => [
                    ['type' => 'driver', 'row' => 1, 'col' => 1],
                ],
            ],
            [
                // Transco / Marcopolo 2-2 avec porte avant + porte tout à l'arrière :
                // Rangée 1 (driver/aisle/door) + 11 rangées x 4 + dernière rangée (2 sièges à gauche + allée + porte arrière droite) = 44 + 2 = 46 places
                'name' => '2-2 · 46 places · 2 portières (Avant & Arrière) · Sans WC',
                'code' => 'LYT-22-46P-2D-REAR',
                'rows' => 13,
                'columns' => 4,
                'aisles' => ['2'],
                'hasBackExtraSeat' => false,
                'specialPositions' => [
                    ['type' => 'driver', 'row' => 1, 'col' => 1],
                    ['type' => 'aisle',  'row' => 1, 'col' => 2],
                    ['type' => 'aisle',  'row' => 1, 'col' => 3],
                    ['type' => 'door',   'row' => 1, 'col' => 4],
                    ['type' => 'aisle',  'row' => 13, 'col' => 3],
                    ['type' => 'door',   'row' => 13, 'col' => 4],
                ],
            ],
            [
                // Transco / Marcopolo Haute Capacité 3-2 avec porte avant + porte tout à l'arrière :
                // Rangée 1 + 11 rangées x 5 + dernière rangée (3 sièges à gauche + allée + porte arrière droite) = 55 + 3 = 58 places
                'name' => '3-2 · 58 places · 2 portières (Avant & Arrière) · Sans WC',
                'code' => 'LYT-32-58P-2D-REAR',
                'rows' => 13,
                'columns' => 5,
                'aisles' => ['3'],
                'hasBackExtraSeat' => false,
                'specialPositions' => [
                    ['type' => 'driver', 'row' => 1, 'col' => 1],
                    ['type' => 'aisle',  'row' => 1, 'col' => 2],
                    ['type' => 'aisle',  'row' => 1, 'col' => 3],
                    ['type' => 'aisle',  'row' => 1, 'col' => 4],
                    ['type' => 'door',   'row' => 1, 'col' => 5],
                    ['type' => 'aisle',  'row' => 13, 'col' => 4],
                    ['type' => 'door',   'row' => 13, 'col' => 5],
                ],
            ],

        ];

        $this->em->wrapInTransaction(function () use ($layoutsCatalog, $io): void {
            foreach ($layoutsCatalog as $data) {
                $layout = $this->em->getRepository(BusLayout::class)->findOneBy(['code' => $data['code']]);

                if (!$layout) {
                    $layout = new BusLayout();
                    $layout->setCode($data['code']);
                    $layout->setAgency(null);
                    $io->writeln(sprintf(' <info>[CRÉATION]</info> Gabarit : <comment>%s</comment>', $data['name']));
                } else {
                    $io->writeln(sprintf(' <info>[ALIGNEMENT]</info> Gabarit : <info>%s</info>', $data['name']));
                }

                $layout->setName($data['name']);
                $layout->setRows($data['rows']);
                $layout->setColumns($data['columns']);
                $layout->setAisles($data['aisles']);
                $layout->setIsValidated(true);
                $layout->setSpecialPositions($data['specialPositions']);
                $layout->setHasBackExtraSeat($data['hasBackExtraSeat']);

                $this->em->persist($layout);
            }
        });

        $io->success('Les 10 gabarits universels sont enregistrés avec une géométrie propre.');

        return Command::SUCCESS;
    }
}
