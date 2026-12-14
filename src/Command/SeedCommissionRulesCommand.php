<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\CommissionRule;
use App\Entity\User;
use App\Enum\CommissionSourceType;
use App\Enum\UserType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:commission:seed-rules',
    description: 'Initialise les règles de commissions par défaut sur les abonnements SaaS (10% Niv.1, 5% Niv.2).',
)]
final class SeedCommissionRulesCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $admin = $this->em->getRepository(User::class)->findOneBy(
            ['userType' => UserType::Platform, 'isActive' => true],
            ['id' => 'ASC']
        );

        if (!$admin instanceof User) {
            $io->error('Aucun administrateur Plateforme actif trouvé. Créez d\'abord le SuperAdmin.');
            return Command::FAILURE;
        }

        $defaults = [
            [
                'name'        => 'Parrainage Direct Abonnement SaaS (Niv. 1)',
                'sourceType'  => CommissionSourceType::Subscription,
                'level'       => 1,
                'maxLevel'    => 2,
                'percentage'  => '10.00',
                'description' => 'Commission directe de 10% versée au parrain d\'une agence lors du règlement de son abonnement.',
            ],
            [
                'name'        => 'Parrainage Indirect Abonnement SaaS (Niv. 2)',
                'sourceType'  => CommissionSourceType::Subscription,
                'level'       => 2,
                'maxLevel'    => 2,
                'percentage'  => '5.00',
                'description' => 'Commission de 2e niveau (5%) versée au parrain du parrain lors du règlement d\'un abonnement.',
            ],
        ];

        $repo = $this->em->getRepository(CommissionRule::class);
        $created = 0;

        foreach ($defaults as $item) {
            $exists = $repo->findOneBy([
                'sourceType' => $item['sourceType'],
                'level'      => $item['level'],
            ]);

            if ($exists instanceof CommissionRule) {
                continue;
            }

            $rule = (new CommissionRule())
                ->setName($item['name'])
                ->setSourceType($item['sourceType'])
                ->setLevel($item['level'])
                ->setMaxLevel($item['maxLevel'])
                ->setPercentage($item['percentage'])
                ->setDescription($item['description'])
                ->setIsActive(true)
                ->setCreatedBy($admin);

            $this->em->persist($rule);
            ++$created;
        }

        $this->em->flush();

        $io->success(sprintf('Initialisation terminée : %d règle(s) de commission créée(s).', $created));
        return Command::SUCCESS;
    }
}
