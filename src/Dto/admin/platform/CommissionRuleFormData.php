<?php

declare(strict_types=1);

namespace App\Dto\admin\platform;

use App\Enum\CommissionSourceType;
use Symfony\Component\Validator\Constraints as Assert;

final class CommissionRuleFormData
{
    #[Assert\NotBlank(message: 'L\'intitulé de la règle est obligatoire.')]
    #[Assert\Length(max: 150)]
    public ?string $name = null;

    #[Assert\NotNull]
    public CommissionSourceType $sourceType = CommissionSourceType::Subscription;

    #[Assert\NotNull]
    #[Assert\Range(min: 1, max: 10)]
    public int $level = 1;

    #[Assert\NotNull]
    #[Assert\Range(min: 1, max: 10)]
    public int $maxLevel = 1;

    #[Assert\NotNull]
    #[Assert\Range(min: 0.01, max: 100)]
    public float $percentage = 5.0;

    #[Assert\Length(max: 1000)]
    public ?string $description = null;

    public bool $isActive = true;
}
