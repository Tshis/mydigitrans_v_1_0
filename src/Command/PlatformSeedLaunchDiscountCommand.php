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
    description: 'Crée la remise promotionnelle de lancement (-50% au 2e mois pour les 5 premières agences).'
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
        $promoName = 'Offre Lancement -50% (2e mois)';

        $discount = $this->em->getRepository(PlatformDiscount::class)->findOneBy(['name' => $promoName]);
        if (!$discount instanceof PlatformDiscount) {
            $discount = (new PlatformDiscount())
                ->setName($promoName)
                ->setCreatedBy($creator);
        }

        $now = new \DateTimeImmutable();
        $discount
            ->setType(FeeType::Percent)
            ->setValue('50.0000')
            ->setCurrency($usd)
            ->setValidFrom($now)
            ->setValidUntil($now->modify('+6 months'))
            ->setMaxUses(5)
            ->setStatus(PlatformDiscountStatus::Active);

        $this->em->persist($discount);
        $this->em->flush();

        $io->success('La remise promotionnelle [-50% au 2e mois — plafond 5 agences] a été enregistrée.');

        return Command::SUCCESS;
    }
}
