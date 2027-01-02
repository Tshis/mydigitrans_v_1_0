<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Currency;
use App\Entity\PlatformDiscount;
use App\Entity\User;
use App\Enum\FeeType;
use App\Enum\PlatformDiscountStatus;
use App\Enum\UserType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:platform:seed-launch-discount',
    description: 'Crée les remises promotionnelles de lancement (100% gratuit au 1er mois, puis -50% au 2e mois pour les 5 premières agences).'
)]
final class PlatformSeedLaunchDiscountCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $creator = $this->em->getRepository(User::class)->findOneBy(['userType' => UserType::Platform])
            ?? $this->em->getRepository(User::class)->findOneBy([]);

        if (!$creator instanceof User) {
            $io->error('Aucun utilisateur plateforme trouvé en base.');
            return Command::FAILURE;
        }

        $usd = $this->em->getRepository(Currency::class)->findOneBy(['code' => 'USD']);

        $promos = [
            [
                'name' => 'Offre Lancement -100% (1er mois)',
                'value' => '100.0000',
            ],
            [
                'name' => 'Offre Lancement -50% (2e mois)',
                'value' => '50.0000',
            ],
        ];

        $now = new \DateTimeImmutable();

        foreach ($promos as $promo) {
            $discount = $this->em->getRepository(PlatformDiscount::class)->findOneBy(['name' => $promo['name']]);
            if (!$discount instanceof PlatformDiscount) {
                $discount = (new PlatformDiscount())
                    ->setName($promo['name'])
                    ->setCreatedBy($creator);
            }

            $discount
                ->setType(FeeType::Percent)
                ->setValue($promo['value'])
                ->setCurrency($usd)
                ->setValidFrom($now)
                ->setValidUntil($now->modify('+3 months'))
                ->setMaxUses(5)
                ->setStatus(PlatformDiscountStatus::Active);

            $this->em->persist($discount);
        }

        $this->em->flush();

        $io->success('Les 2 remises promotionnelles [-100% au 1er mois, -50% au 2e mois — plafond 5 agences] ont été enregistrées.');

        return Command::SUCCESS;
    }
}
