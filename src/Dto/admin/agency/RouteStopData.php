<?php

declare(strict_types=1);

namespace App\Dto\admin\agency;

use App\Entity\City;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Escale intermédiaire d'une ligne de transport (RouteStop).
 */
final class RouteStopData
{
    #[Assert\NotNull(message: 'Sélectionnez la ville de la succursale.')]
    public ?City $city = null;

    #[Assert\NotBlank(message: 'Choisissez le pays.')]
    #[Assert\Country(message: 'Le pays sélectionné est invalide.')]
    public ?string $country = 'CD';

    #[Assert\NotNull(message: 'Indiquez la distance depuis le départ.')]
    #[Assert\Positive(message: 'La distance doit être supérieure à 0 km.')]
    public ?float $distance = null;

    #[Assert\NotBlank(message: 'Indiquez la durée estimée depuis le départ (ex: 2h15 ou 135).')]
    #[Assert\Regex(
        pattern: '/^(\d+h\d{1,2}|\d+)$/i',
        message: 'Format invalide. Utilisez par exemple 2h15 ou un nombre de minutes (ex: 135).'
    )]
    public ?string $duration = null;
}
