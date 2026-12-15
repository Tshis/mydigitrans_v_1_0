<?php

declare(strict_types=1);

namespace App\Dto\admin\platform;

use Symfony\Component\Validator\Constraints as Assert;

final class CurrencyFormData
{
    #[Assert\NotBlank(message: 'Le code ISO est obligatoire.')]
    #[Assert\Length(min: 3, max: 10, minMessage: 'Minimum {{ limit }} caractères.', maxMessage: 'Maximum {{ limit }} caractères.')]
    #[Assert\Regex(pattern: '/^[A-Za-z0-9_-]+$/', message: 'Le code ISO ne doit contenir que des lettres ou chiffres.')]
    public ?string $code = null;

    #[Assert\NotBlank(message: 'Le nom complet de la devise est obligatoire.')]
    #[Assert\Length(max: 100)]
    public ?string $name = null;
}
