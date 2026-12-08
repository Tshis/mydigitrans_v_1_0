<?php

declare(strict_types=1);

namespace App\Dto\admin\platform;

use App\Entity\Agency;
use App\Entity\SubscriptionPlan;
use App\Enum\SubscriptionPaymentMethod;
use Symfony\Component\Validator\Constraints as Assert;

final class SubscriptionFormData
{
    #[Assert\NotNull(message: 'Veuillez sélectionner une compagnie partenaire.')]
    public ?Agency $agency = null;

    #[Assert\NotNull(message: 'Veuillez sélectionner un forfait SaaS.')]
    public ?SubscriptionPlan $plan = null;

    #[Assert\NotNull(message: 'La date de prise d\'effet est obligatoire.')]
    public ?\DateTimeImmutable $startAt = null;

    #[Assert\NotNull(message: 'La date de fin de validité est obligatoire.')]
    #[Assert\GreaterThan(propertyPath: 'startAt', message: 'La date de fin doit être postérieure à la date de prise d\'effet.')]
    public ?\DateTimeImmutable $endAt = null;

    #[Assert\NotNull(message: 'Le montant perçu est obligatoire.')]
    #[Assert\PositiveOrZero(message: 'Le montant ne peut pas être négatif.')]
    public ?float $price = null;

    #[Assert\NotNull(message: 'Veuillez choisir le mode de règlement.')]
    public ?SubscriptionPaymentMethod $paymentMethod = SubscriptionPaymentMethod::Manual;

    public ?int $discountId = null;
}
