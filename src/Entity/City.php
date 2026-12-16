<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\ActiveStatus;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'city')]
#[ORM\UniqueConstraint(name: 'uniq_city_code', columns: ['code'])]
#[ORM\UniqueConstraint(name: 'uniq_city_country_normalized', columns: ['country_code', 'normalized_name'])]
#[ORM\Index(name: 'idx_city_country_status', columns: ['country_code', 'status'])]
class City
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private ?int $id = null;

    #[ORM\Column(type: Types::STRING, length: 24)]
    private string $code = '';

    #[ORM\Column(type: Types::STRING, length: 120)]
    private string $name = '';

    #[ORM\Column(name: 'normalized_name', type: Types::STRING, length: 120)]
    private string $normalizedName = '';

    #[ORM\Column(name: 'country_code', type: Types::STRING, length: 2)]
    private string $countryCode = 'CD';

    #[ORM\Column(type: Types::STRING, length: 120, nullable: true)]
    private ?string $region = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 7, nullable: true)]
    private ?string $latitude = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 7, nullable: true)]
    private ?string $longitude = null;

    #[ORM\Column(type: Types::STRING, length: 20, enumType: ActiveStatus::class)]
    private ActiveStatus $status = ActiveStatus::Active;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false)]
    private ?User $createdBy = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function setCode(string $code): self
    {
        $this->code = $code;
        return $this;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): self
    {
        $trimmed = trim($name);
        $this->name = $trimmed;
        $this->normalizedName = mb_strtolower($trimmed);
        return $this;
    }

    public function getNormalizedName(): string
    {
        return $this->normalizedName;
    }

    public function getCountryCode(): string
    {
        return $this->countryCode;
    }

    public function setCountryCode(string $countryCode): self
    {
        $this->countryCode = strtoupper(trim($countryCode));
        return $this;
    }

    public function getRegion(): ?string
    {
        return $this->region;
    }

    public function setRegion(?string $region): self
    {
        $this->region = null !== $region && '' !== trim($region) ? trim($region) : null;
        return $this;
    }

    public function getLatitude(): ?string
    {
        return $this->latitude;
    }

    public function setLatitude(?string $latitude): self
    {
        $this->latitude = $latitude;
        return $this;
    }

    public function getLongitude(): ?string
    {
        return $this->longitude;
    }

    public function setLongitude(?string $longitude): self
    {
        $this->longitude = $longitude;
        return $this;
    }

    public function getStatus(): ActiveStatus
    {
        return $this->status;
    }

    public function setStatus(ActiveStatus $status): self
    {
        $this->status = $status;
        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getCreatedBy(): ?User
    {
        return $this->createdBy;
    }

    public function setCreatedBy(User $createdBy): static
    {
        $this->createdBy = $createdBy;

        return $this;
    }

    public function __toString(): string
    {
        return $this->name;
    }
}
