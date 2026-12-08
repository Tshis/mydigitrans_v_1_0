<?php

declare(strict_types=1);

namespace App\Dto\admin\platform;

use App\Entity\SubscriptionPlan;
use Symfony\Component\Validator\Constraints as Assert;

final class PlatformAgencyEditData
{
    #[Assert\NotBlank(message: 'La raison sociale de la compagnie est obligatoire.')]
    #[Assert\Length(max: 150)]
    public ?string $name = null;

    #[Assert\NotBlank(message: 'L\'adresse email officielle est obligatoire.')]
    #[Assert\Email(message: 'Adresse email invalide.')]
    public ?string $email = null;

    #[Assert\NotBlank(message: 'Le téléphone officiel est obligatoire.')]
    #[Assert\Length(max: 30)]
    public ?string $phone = null;

    #[Assert\NotBlank(message: 'L\'adresse physique du siège est obligatoire.')]
    #[Assert\Length(max: 255)]
    public ?string $address = null;

    #[Assert\Length(max: 80)]
    public ?string $registrationNumber = null;

    #[Assert\Length(max: 80)]
    public ?string $taxNumber = null;

    public ?SubscriptionPlan $plan = null;

    public ?\DateTimeImmutable $expiredAt = null;

    public bool $isVerified = false;

    public bool $isActive = true;
}
