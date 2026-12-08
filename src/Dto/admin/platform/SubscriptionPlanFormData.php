<?php

declare(strict_types=1);

namespace App\Dto\admin\platform;

use App\Entity\Currency;
use App\Entity\Feature;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Symfony\Component\Validator\Constraints as Assert;

final class SubscriptionPlanFormData
{
    #[Assert\NotBlank(message: 'Le nom du forfait est obligatoire.')]
    #[Assert\Length(max: 100, maxMessage: 'Le nom ne doit pas dépasser {{ limit }} caractères.')]
    public ?string $name = null;

    #[Assert\NotNull(message: 'Le tarif est obligatoire.')]
    #[Assert\PositiveOrZero(message: 'Le tarif ne peut pas être négatif.')]
    public ?float $price = 0.0;

    #[Assert\NotNull(message: 'Veuillez sélectionner une devise.')]
    public ?Currency $currency = null;

    #[Assert\NotNull(message: 'La durée de validité est obligatoire.')]
    #[Assert\Positive(message: 'La durée doit être d\'au moins 1 jour.')]
    public ?int $durationDays = 30;

    #[Assert\Positive(message: 'Le nombre de gares doit être positif ou laissé vide pour illimité.')]
    public ?int $maxBranches = null;

    #[Assert\Positive(message: 'Le nombre de bus doit être positif ou laissé vide pour illimité.')]
    public ?int $maxBuses = null;

    #[Assert\Positive(message: 'Le nombre d\'utilisateurs doit être positif ou laissé vide pour illimité.')]
    public ?int $maxUsers = null;

    #[Assert\Positive(message: 'La durée d\'essai promotionnel doit être positive.')]
    public ?int $promoTrialDays = null;

    public ?\DateTimeImmutable $promoStartsAt = null;

    #[Assert\GreaterThan(propertyPath: 'promoStartsAt', message: 'La fin de la campagne promo doit être postérieure au début.')]
    public ?\DateTimeImmutable $promoEndsAt = null;

    #[Assert\Positive(message: 'Le plafond d\'agences promotionnelles doit être positif.')]
    public ?int $promoMaxAgencies = null;

    public bool $isActive = true;

    /** 
     * @var Collection<int, Feature> 
     * */
    public Collection $features;

    public function __construct()
    {
        $this->features = new ArrayCollection();
    }

    public function addFeature(Feature $feature): void
    {
        if (!$this->features->contains($feature)) {
            $this->features->add($feature);
        }
    }

    public function removeFeature(Feature $feature): void
    {
        $this->features->removeElement($feature);
    }
}
