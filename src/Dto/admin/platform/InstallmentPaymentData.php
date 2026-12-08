<?php

declare(strict_types=1);

namespace App\Dto\admin\platform;

use App\Enum\SubscriptionPaymentMethod;
use Symfony\Component\Validator\Constraints as Assert;

final class InstallmentPaymentData
{
    #[Assert\NotNull(message: 'Le montant encaissé est obligatoire.')]
    #[Assert\Positive(message: 'Le montant doit être supérieur à 0.')]
    public ?float $amount = null;

    #[Assert\NotNull(message: 'Veuillez sélectionner le mode de règlement.')]
    public SubscriptionPaymentMethod $paymentMethod = SubscriptionPaymentMethod::Manual;

    public ?\DateTimeImmutable $startAt = null;
}
