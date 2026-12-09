<?php

declare(strict_types=1);

namespace App\Dto\admin\platform;

use App\Entity\Currency;
use App\Enum\FeeType;
use Symfony\Component\Validator\Constraints as Assert;

final class PlatformDiscountFormData
{
    #[Assert\NotBlank(message: 'Le libellé de la remise est obligatoire.')]
    #[Assert\Length(max: 120)]
    public ?string $name = null;

    #[Assert\NotNull(message: 'Veuillez sélectionner le type de remise.')]
    public FeeType $type = FeeType::Percent;

    #[Assert\NotNull(message: 'La valeur est obligatoire.')]
    #[Assert\Positive(message: 'La valeur doit être strictement positive.')]
    public ?float $value = 50.0;

    public ?Currency $currency = null;

    #[Assert\NotNull(message: 'La date de début de validité est obligatoire.')]
    public ?\DateTimeImmutable $validFrom = null;

    #[Assert\GreaterThan(propertyPath: 'validFrom', message: 'La date de fin doit être postérieure à la date de début.')]
    public ?\DateTimeImmutable $validUntil = null;

    #[Assert\Positive(message: 'Le plafond d\'utilisations doit être positif (ex: 5).')]
    public ?int $maxUses = 5;

    public bool $isActive = true;
}
