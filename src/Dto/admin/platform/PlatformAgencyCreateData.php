<?php

declare(strict_types=1);

namespace App\Dto\admin\platform;

use App\Entity\Currency;
use App\Entity\SubscriptionPlan;
use App\Enum\SubscriptionStatus;
use Symfony\Component\Validator\Constraints as Assert;

final class PlatformAgencyCreateData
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

    #[Assert\NotBlank(message: 'Le prénom du responsable est obligatoire.')]
    #[Assert\Length(max: 100)]
    public ?string $ownerFirstname = null;

    #[Assert\NotBlank(message: 'Le nom du responsable est obligatoire.')]
    #[Assert\Length(max: 100)]
    public ?string $ownerLastname = null;

    #[Assert\NotBlank(message: 'L\'email de connexion Admin Agence est obligatoire.')]
    #[Assert\Email(message: 'Adresse email Admin invalide.')]
    public ?string $ownerEmail = null;

    #[Assert\NotBlank(message: 'Le mot de passe provisoire est obligatoire.')]
    #[Assert\Length(min: 8, minMessage: 'Le mot de passe doit contenir au moins {{ limit }} caractères.')]
    public ?string $ownerPassword = 'Mdt@2026!';

    #[Assert\NotBlank(message: 'Veuillez sélectionner un pays.')]
    #[Assert\Country(message: 'Code pays invalide.')]
    public ?string $country = 'CD';

    #[Assert\NotBlank(message: 'La ville du siège est obligatoire.')]
    #[Assert\Length(max: 100)]
    public ?string $city = 'Kinshasa';

    #[Assert\NotNull(message: 'Veuillez sélectionner la devise de base.')]
    public ?Currency $baseCurrency = null;

    #[Assert\NotNull(message: 'Veuillez sélectionner un forfait SaaS.')]
    public ?SubscriptionPlan $plan = null;

    #[Assert\NotNull(message: 'Veuillez choisir le statut initial de la licence.')]
    public SubscriptionStatus $subscriptionStatus = SubscriptionStatus::Active;

    #[Assert\NotNull(message: 'La date d\'échéance initiale est obligatoire.')]
    public ?\DateTimeImmutable $expiredAt = null;

    public bool $isVerified = true;
}
