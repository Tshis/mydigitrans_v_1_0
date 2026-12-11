<?php

declare(strict_types=1);

namespace App\Dto\admin\platform;

use Symfony\Component\Validator\Constraints as Assert;

final class BusLayoutEditData
{
    #[Assert\NotBlank(message: 'La désignation commerciale du gabarit est obligatoire.')]
    #[Assert\Length(max: 120)]
    public ?string $name = null;
}
