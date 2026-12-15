<?php

declare(strict_types=1);

namespace App\Dto\admin\platform;

use App\Entity\Invoice;
use App\Enum\PlatformOperationType;
use Symfony\Component\Validator\Constraints as Assert;

final class PlatformDepositFormData
{
    #[Assert\NotNull]
    public PlatformOperationType $operationType = PlatformOperationType::SubscriptionPayment;

    public ?Invoice $invoice = null;

    #[Assert\NotNull(message: 'Le montant encaissé est obligatoire.')]
    #[Assert\Positive(message: 'Le montant doit être supérieur à 0.')]
    public ?float $amount = null;

    #[Assert\NotBlank(message: 'Le libellé de caisse est obligatoire.')]
    #[Assert\Length(max: 255)]
    public ?string $description = null;
}
