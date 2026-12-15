<?php

declare(strict_types=1);

namespace App\Dto\admin\platform;

use App\Entity\PlatformBranch;
use Symfony\Component\Validator\Constraints as Assert;

final class PlatformExpenseFormData
{
    #[Assert\NotNull(message: 'La succursale / direction est obligatoire.')]
    public ?PlatformBranch $platformBranch = null;

    #[Assert\NotBlank(message: 'L\'intitulé de la dépense est obligatoire.')]
    #[Assert\Length(max: 150)]
    public ?string $name = null;

    #[Assert\NotNull(message: 'Le montant à décaisser est obligatoire.')]
    #[Assert\Positive(message: 'Le montant doit être supérieur à 0.')]
    public ?float $amount = null;

    #[Assert\NotBlank(message: 'La description détaillée est obligatoire.')]
    #[Assert\Length(max: 500)]
    public ?string $description = null;
}
