<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\City;
use App\Service\SystemActor;
use App\Enum\ActiveStatus;
use App\Service\ReferenceGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:location:import-cities',
    description: 'Importe des villes depuis un fichier CSV (country_code;region;name;lat;lon) ou GeoNames (cities5000.txt) sans doublon.',
    /**
 * Command pour charger la base : php bin/console app:location:import-cities cities/cities5000.txt --countries=CD,CG,AO,ZM,RW,BI,UG,TZ,KE,CM,GA,CF,TD,GQ,CI,SN,ML,BF,NE,TG,BJ,GN,MG,MW,ZW,BW,NA,ZA,NG,GH
 */
)]
final class ImportCitiesCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ReferenceGenerator $referenceGenerator,
        private readonly SystemActor $systemActor
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('file', InputArgument::REQUIRED, 'Chemin vers le fichier CSV ou GeoNames (.txt)')
            ->addOption('countries', 'c', InputOption::VALUE_OPTIONAL, 'Codes ISO-2 séparés par des virgules (ex: CD,CG,AO,ZM)', '');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $filePath = (string) $input->getArgument('file');
        $rawCountries = trim((string) $input->getOption('countries'));
        $robot = $this->systemActor->get();

        if (!is_file($filePath)) {
            $io->error(sprintf('Fichier introuvable : %s', $filePath));
            return Command::FAILURE;
        }

        $allowedCountries = '' !== $rawCountries
            ? array_filter(array_map(static fn(string $c): string => strtoupper(trim($c)), explode(',', $rawCountries)))
            : [];

        $handle = fopen($filePath, 'rb');
        if (false === $handle) {
            $io->error('Impossible d\'ouvrir le fichier.');
            return Command::FAILURE;
        }

        $repo = $this->em->getRepository(City::class);
        $seenKeys = [];
        $imported = 0;
        $skipped = 0;
        $batch = 0;

        while (false !== ($line = fgets($handle))) {
            $line = trim($line);
            if ('' === $line || str_starts_with($line, '#')) {
                continue;
            }

            if (str_contains($line, "\t")) {
                $cols = explode("\t", $line);
                if (\count($cols) < 9) {
                    continue;
                }
                $name = trim($cols[1]);
                $lat = trim($cols[4]);
                $lon = trim($cols[5]);
                $country = strtoupper(trim($cols[8]));
                $region = isset($cols[10]) && '' !== trim($cols[10]) ? trim($cols[10]) : null;
            } else {
                $sep = str_contains($line, ';') ? ';' : ',';
                $cols = str_getcsv($line, $sep);
                if (\count($cols) < 3) {
                    continue;
                }
                $country = strtoupper(trim((string) $cols[0]));
                $region = '' !== trim((string) $cols[1]) ? trim((string) $cols[1]) : null;
                $name = trim((string) $cols[2]);
                $lat = isset($cols[3]) && '' !== trim((string) $cols[3]) ? trim((string) $cols[3]) : null;
                $lon = isset($cols[4]) && '' !== trim((string) $cols[4]) ? trim((string) $cols[4]) : null;

                if ('COUNTRY_CODE' === $country || 'PAYS' === $country) {
                    continue;
                }
            }

            if (2 !== \strlen($country) || '' === $name) {
                continue;
            }
            if ([] !== $allowedCountries && !\in_array($country, $allowedCountries, true)) {
                continue;
            }

            $normalized = mb_strtolower($name);
            $uniqueKey = $country . '|' . $normalized;

            if (isset($seenKeys[$uniqueKey]) || null !== $repo->findOneBy(['countryCode' => $country, 'normalizedName' => $normalized])) {
                ++$skipped;
                continue;
            }
            $seenKeys[$uniqueKey] = true;

            $city = (new City())
                ->setCode($this->referenceGenerator->next(City::class, 'code', 'CTY'))
                ->setName($name)
                ->setCountryCode($country)
                ->setRegion($region)
                ->setLatitude(is_numeric($lat) ? number_format((float) $lat, 7, '.', '') : null)
                ->setLongitude(is_numeric($lon) ? number_format((float) $lon, 7, '.', '') : null)
                ->setStatus(ActiveStatus::Active)
                ->setCreatedBy($robot);

            $this->em->persist($city);
            ++$imported;
            ++$batch;

            if ($batch >= 100) {
                $this->em->flush();
                $this->em->clear();
                $robot = $this->systemActor->get();
                $repo = $this->em->getRepository(City::class);
                $batch = 0;
            }
        }

        fclose($handle);
        $this->em->flush();

        $io->success(sprintf('Import terminé : %d ville(s) ajoutée(s), %d doublon(s) ignoré(s).', $imported, $skipped));
        return Command::SUCCESS;
    }
}
