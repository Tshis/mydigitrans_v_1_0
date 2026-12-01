<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\AgencyRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: AgencyRepository::class)]
#[ORM\Table(name: 'agency')]
#[ORM\HasLifecycleCallbacks]
class Agency
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 150)]
    private ?string $name = null;

    #[ORM\Column(length: 100, unique: true, nullable: true)]
    private ?string $registrationNumber = null;

    #[ORM\Column(length: 100, unique: true, nullable: true)]
    private ?string $taxNumber = null;

    #[ORM\Column(length: 30)]
    private ?string $phone = null;

    #[ORM\Column(length: 180, unique: true)]
    private ?string $email = null;

    #[ORM\Column(length: 255)]
    private ?string $address = null;

    #[ORM\Column]
    private bool $isActive = true;

    #[ORM\Column(length: 100)]
    private ?string $country = null;

    #[ORM\Column(length: 100)]
    private ?string $city = null;

    #[ORM\Column]
    private ?\DateTimeImmutable $createdAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $updatedAt = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $updatedBy = null;

    #[ORM\Column(length: 160, unique: true)]
    private ?string $slug = null;

    #[ORM\Column(length: 50, unique: true)]
    private ?string $code = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $logo = null;

    #[ORM\ManyToOne(targetEntity: Currency::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Currency $defaultCurrency = null;

    #[ORM\Column]
    private bool $isVerified = false;

    /**
     * Utilisateur (partenaire / apporteur d'affaires) qui a parrainé cette agence
     * et qui perçoit les commissions associées.
     */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'parent_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $parent = null;

    /**
     * @var Collection<int, Role>
     */
    #[ORM\OneToMany(targetEntity: Role::class, mappedBy: 'agency')]
    private Collection $roles;

    /**
     * @var Collection<int, FundTransfer>
     */
    #[ORM\OneToMany(targetEntity: FundTransfer::class, mappedBy: 'agency')]
    private Collection $fundTransfers;

    /**
     * Type de pénalité d'annulation (FeeType::Percent ou FeeType::Fixed en devise de base).
     */
    #[ORM\Column(enumType: \App\Enum\FeeType::class, length: 30, options: ['default' => 'percent'])]
    private \App\Enum\FeeType $cancellationFeeType = \App\Enum\FeeType::Percent;

    /**
     * Valeur de la pénalité d'annulation (% ou montant fixe en devise de base).
     */
    #[ORM\Column(type: \Doctrine\DBAL\Types\Types::DECIMAL, precision: 15, scale: 2, options: ['default' => '0.00'])]
    private string $cancellationFeeValue = '0.00';



    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->roles = new ArrayCollection();
        $this->fundTransfers = new ArrayCollection();
    }

    #[ORM\PreUpdate]
    public function touchUpdatedAt(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getRegistrationNumber(): ?string
    {
        return $this->registrationNumber;
    }

    public function setRegistrationNumber(?string $registrationNumber): static
    {
        $this->registrationNumber = $registrationNumber;

        return $this;
    }

    public function getTaxNumber(): ?string
    {
        return $this->taxNumber;
    }

    public function setTaxNumber(?string $taxNumber): static
    {
        $this->taxNumber = $taxNumber;

        return $this;
    }

    public function getPhone(): ?string
    {
        return $this->phone;
    }

    public function setPhone(string $phone): static
    {
        $this->phone = $phone;

        return $this;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(string $email): static
    {
        $this->email = $email;

        return $this;
    }

    public function getAddress(): ?string
    {
        return $this->address;
    }

    public function setAddress(string $address): static
    {
        $this->address = $address;

        return $this;
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function setIsActive(bool $isActive): static
    {
        $this->isActive = $isActive;

        return $this;
    }

    public function getCountry(): ?string
    {
        return $this->country;
    }

    public function setCountry(string $country): static
    {
        $this->country = $country;

        return $this;
    }

    public function getCity(): ?string
    {
        return $this->city;
    }

    public function setCity(string $city): static
    {
        $this->city = $city;

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getUpdatedBy(): ?User
    {
        return $this->updatedBy;
    }

    public function setUpdatedBy(?User $updatedBy): static
    {
        $this->updatedBy = $updatedBy;

        return $this;
    }

    public function getSlug(): ?string
    {
        return $this->slug;
    }

    public function setSlug(string $slug): static
    {
        $this->slug = $slug;

        return $this;
    }

    public function getCode(): ?string
    {
        return $this->code;
    }

    public function setCode(string $code): static
    {
        $this->code = $code;

        return $this;
    }

    public function getLogo(): ?string
    {
        return $this->logo;
    }

    public function setLogo(?string $logo): static
    {
        $this->logo = $logo;

        return $this;
    }

    public function getDefaultCurrency(): ?Currency
    {
        return $this->defaultCurrency;
    }

    public function setDefaultCurrency(?Currency $defaultCurrency): static
    {
        $this->defaultCurrency = $defaultCurrency;

        return $this;
    }

    public function isVerified(): bool
    {
        return $this->isVerified;
    }

    public function setIsVerified(bool $isVerified): static
    {
        $this->isVerified = $isVerified;

        return $this;
    }

    public function getParent(): ?User
    {
        return $this->parent;
    }

    public function setParent(?User $parent): static
    {
        $this->parent = $parent;

        return $this;
    }

    public function __toString(): string
    {
        return (string) $this->name;
    }

    /**
     * @return Collection<int, Role>
     */
    public function getRoles(): Collection
    {
        return $this->roles;
    }

    public function addRole(Role $role): static
    {
        if (!$this->roles->contains($role)) {
            $this->roles->add($role);
            $role->setAgency($this);
        }

        return $this;
    }

    public function removeRole(Role $role): static
    {
        if ($this->roles->removeElement($role)) {
            // set the owning side to null (unless already changed)
            if ($role->getAgency() === $this) {
                $role->setAgency(null);
            }
        }

        return $this;
    }

    /**
     * @return Collection<int, FundTransfer>
     */
    public function getFundTransfers(): Collection
    {
        return $this->fundTransfers;
    }

    public function addFundTransfer(FundTransfer $fundTransfer): static
    {
        if (!$this->fundTransfers->contains($fundTransfer)) {
            $this->fundTransfers->add($fundTransfer);
            $fundTransfer->setAgency($this);
        }

        return $this;
    }

    public function removeFundTransfer(FundTransfer $fundTransfer): static
    {
        if ($this->fundTransfers->removeElement($fundTransfer)) {
            // set the owning side to null (unless already changed)
            if ($fundTransfer->getAgency() === $this) {
                $fundTransfer->setAgency(null);
            }
        }

        return $this;
    }

    public function getCancellationFeeType(): \App\Enum\FeeType
    {
        return $this->cancellationFeeType;
    }

    public function setCancellationFeeType(\App\Enum\FeeType $cancellationFeeType): static
    {
        $this->cancellationFeeType = $cancellationFeeType;

        return $this;
    }

    public function getCancellationFeeValue(): string
    {
        return $this->cancellationFeeValue;
    }

    public function setCancellationFeeValue(string $cancellationFeeValue): static
    {
        $this->cancellationFeeValue = $cancellationFeeValue;

        return $this;
    }
}
