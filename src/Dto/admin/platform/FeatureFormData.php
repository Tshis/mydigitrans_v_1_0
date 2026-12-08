<?php

declare(strict_types=1);

namespace App\Dto\admin\platform;

use Symfony\Component\Validator\Constraints as Assert;

final class FeatureFormData
{
    #[Assert\NotBlank(message: 'Le code technique est obligatoire.')]
    #[Assert\Length(max: 80)]
    #[Assert\Regex(pattern: '/^[a-z0-9_]+$/', message: 'Utilisez uniquement des minuscules, chiffres et underscores (_).')]
    public ?string $code = null;

    #[Assert\NotBlank(message: 'Le nom du module est obligatoire.')]
    #[Assert\Length(max: 150)]
    public ?string $name = null;

    #[Assert\Length(max: 500)]
    public ?string $description = null;

    public bool $isActive = true;
}
