<?php

declare(strict_types=1);

namespace App\Dto\admin\platform;

use App\Entity\User;
use Symfony\Component\Validator\Constraints as Assert;

final class PartnerFormData
{
    public ?User $parent = null;

    #[Assert\NotBlank(message: 'Le prénom du partenaire est obligatoire.')]
    #[Assert\Length(min: 2, max: 100)]
    public ?string $firstname = null;

    #[Assert\NotBlank(message: 'Le nom du partenaire est obligatoire.')]
    #[Assert\Length(min: 2, max: 100)]
    public ?string $lastname = null;

    #[Assert\NotBlank(message: 'L\'adresse email est obligatoire.')]
    #[Assert\Email(message: 'Adresse email invalide.')]
    #[Assert\Length(max: 180)]
    public ?string $email = null;

    #[Assert\NotBlank(message: 'Le numéro de téléphone mobile est obligatoire.')]
    #[Assert\Length(min: 8, max: 30)]
    public ?string $phone = null;

    #[Assert\Length(min: 6, max: 100, minMessage: 'Le mot de passe doit contenir au moins {{ limit }} caractères.')]
    public ?string $password = null;

    public bool $isActive = true;
}
