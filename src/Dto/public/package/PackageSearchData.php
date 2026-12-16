<?php

declare(strict_types=1);

namespace App\Dto\public\package;

use App\Enum\PackageWeightRange;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

final class PackageSearchData
{
    #[Assert\NotNull(message: 'Sélectionnez la ville de départ.')]
    public ?\App\Entity\City $departure = null;

    #[Assert\NotNull(message: 'Sélectionnez la destination.')]
    public ?\App\Entity\City $arrival = null;


    /**
     * Facultative : sans date, la recherche porte sur les prochains départs.
     */
    #[Assert\GreaterThanOrEqual('today', message: 'La date ne peut pas être dans le passé.')]
    #[Assert\LessThanOrEqual('+90 days', message: 'Vous ne pouvez rechercher que sur les 90 prochains jours.')]
    public ?\DateTimeImmutable $date = null;

    /** Facultatif : nature du colis, conservée pour l'étape d'expédition. */
    #[Assert\Length(max: 100, maxMessage: 'Le type de colis ne peut pas dépasser {{ limit }} caractères.')]
    public ?string $packageType = null;

    #[Assert\NotNull(message: 'Choisissez une tranche de poids.')]
    public ?PackageWeightRange $weightRange = PackageWeightRange::UpTo5;

    #[Assert\Callback]
    public function validateCities(ExecutionContextInterface $context): void
    {
        if (null === $this->departure || null === $this->arrival) {
            return;
        }

        if ($this->departure->getId() === $this->arrival->getId()) {
            $context->buildViolation('La ville d\'arrivée doit être différente de la ville de départ.')
                ->atPath('arrival')
                ->addViolation();
        }
    }
}
