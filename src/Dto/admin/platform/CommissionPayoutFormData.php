<?php

declare(strict_types=1);

namespace App\Dto\admin\platform;

use App\Entity\Currency;
use App\Entity\User;
use Symfony\Component\Validator\Constraints as Assert;

final class CommissionPayoutFormData
{
    #[Assert\NotNull(message: 'Veuillez sélectionner l\'apporteur bénéficiaire.')]
    public ?User $user = null;

    #[Assert\NotNull(message: 'Veuillez sélectionner la devise de règlement.')]
    public ?Currency $currency = null;

    #[Assert\NotBlank(message: 'Veuillez choisir le canal de règlement.')]
    #[Assert\Length(max: 50)]
    public string $method = 'Mobile Money';
}
