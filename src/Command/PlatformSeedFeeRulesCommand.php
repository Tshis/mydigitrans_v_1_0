<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Currency;
use App\Entity\PlatformFeeRule;
use App\Enum\FeeSourceType;
use App\Enum\FeeType;
use App\Service\SystemActor;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:platform:seed-fee-rules',
    description: 'Initialise les règles globales de frais de plateforme à l\'usage (0,50 USD par billet utilisé et par colis livré).'
)]
final class PlatformSeedFeeRulesCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SystemActor $systemActor,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $actor = $this->systemActor->get();
        $usd = $this->em->getRepository(Currency::class)->findOneBy(['code' => 'USD']);

        if (!$usd instanceof Currency) {
            $io->error('La devise USD est introuvable. Exécutez d\'abord app:platform:seed-currencies.');
            return Command::FAILURE;
        }

        $rules = [
            [
                'name'       => 'Frais standard billet utilisé (0,50 USD)',
                'sourceType' => FeeSourceType::Reservation,
                'feeType'    => FeeType::Fixed,
                'value'      => '0.5000',
            ],
            [
                'name'       => 'Frais standard colis livré (0,50 USD)',
                'sourceType' => FeeSourceType::Shipment,
                'feeType'    => FeeType::Fixed,
                'value'      => '0.5000',
            ],
        ];

        foreach ($rules as $item) {
            $rule = $this->em->getRepository(PlatformFeeRule::class)->findOneBy([
                'sourceType' => $item['sourceType'],
                'agency'     => null,
            ]);

            if (!$rule instanceof PlatformFeeRule) {
                $rule = (new PlatformFeeRule())
                    ->setSourceType($item['sourceType'])
                    ->setAgency(null)
                    ->setCreatedBy($actor);
            }

            $rule
                ->setName($item['name'])
                ->setFeeType($item['feeType'])
                ->setValue($item['value'])
                ->setCurrency($usd)
                ->setIsActive(true);

            $this->em->persist($rule);
        }

        $this->em->flush();

        $io->success('Les règles globales de frais de plateforme (0,50 USD / billet et 0,50 USD / colis) ont été enregistrées.');

        return Command::SUCCESS;
    }
}
