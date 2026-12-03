<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\ORM\EntityManagerInterface;

final class ReferenceGenerator
{
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {}

    /**
     * Génère un code unique non prédictible et illimité dans le temps (ex: PAY-2612-8F3K9A, SES-2612-4M9P2X).
     *
     * @param class-string $entityClass
     */
    public function next(string $entityClass, string $field, string $prefix): string
    {
        $repo = $this->em->getRepository($entityClass);
        $ym = (new \DateTimeImmutable())->format('ym');

        do {
            $token = '';
            for ($i = 0; $i < 6; ++$i) {
                $token .= self::ALPHABET[random_int(0, 31)];
            }
            $candidate = sprintf('%s-%s-%s', strtoupper($prefix), $ym, $token);
        } while (null !== $repo->findOneBy([$field => $candidate]));

        return $candidate;
    }
}
