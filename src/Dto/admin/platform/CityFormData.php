<?php

declare(strict_types=1);

namespace App\Dto\admin\platform;

use Symfony\Component\Validator\Constraints as Assert;

final class CityFormData
{
    #[Assert\NotBlank(message: 'Le nom de la ville est obligatoire.')]
    #[Assert\Length(max: 120)]
    public ?string $name = null;

    #[Assert\NotBlank(message: 'Le pays est obligatoire.')]
    #[Assert\Country]
    public string $countryCode = 'CD';

    #[Assert\Length(max: 120)]
    public ?string $region = null;

    #[Assert\Range(min: -90, max: 90, notInRangeMessage: 'La latitude doit être comprise entre -90 et 90.')]
    public ?float $latitude = null;

    #[Assert\Range(min: -180, max: 180, notInRangeMessage: 'La longitude doit être comprise entre -180 et 180.')]
    public ?float $longitude = null;

    public bool $isActive = true;
}
