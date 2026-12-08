<?php

declare(strict_types=1);

namespace App\Dto\admin\platform;

use App\Entity\Agency;
use App\Entity\Currency;
use App\Enum\FeeSourceType;
use App\Enum\FeeType;
use Symfony\Component\Validator\Constraints as Assert;

final class FeeRuleFormData
{
    #[Assert\NotNull(message: 'Veuillez choisir la source déclencheuse.')]
    public ?FeeSourceType $sourceType = FeeSourceType::Reservation;

    #[Assert\NotNull(message: 'Veuillez choisir le type de prélèvement.')]
    public ?FeeType $feeType = FeeType::Fixed;

    #[Assert\NotNull(message: 'La valeur est obligatoire.')]
    #[Assert\Positive(message: 'La valeur doit être strictement positive.')]
    public ?float $value = 1.00;

    public ?Currency $currency = null;

    public ?Agency $agency = null;

    public bool $isActive = true;
}
