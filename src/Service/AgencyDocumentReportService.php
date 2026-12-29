<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Agency;
use App\Entity\Branch;
use App\Entity\BusDocument;
use App\Enum\BranchStatus;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

final class AgencyDocumentReportService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {}

    /**
     * Audit de conformité des documents de bord de la flotte (valides vs expirés).
     *
     * @return array<string, mixed>
     */
    public function getDocumentsAuditReport(
        Agency $agency,
        ?string $docTypeFilter,
        ?string $statusFilter
    ): array {
        $today = (new \DateTimeImmutable())->setTime(0, 0);

        $branches = $this->em->getRepository(Branch::class)->findBy(
            ['agency' => $agency, 'status' => BranchStatus::Opened],
            ['name' => 'ASC']
        );
        $branchesList = array_map(static fn(Branch $b): array => [
            'code' => (string) $b->getCode(),
            'name' => (string) $b->getName(),
        ], $branches);

        $qb = $this->em->createQueryBuilder()
            ->select('d', 'b', 'ub', 'cb')
            ->from(BusDocument::class, 'd')
            ->join('d.bus', 'b')
            ->leftJoin('d.updatedBy', 'ub')
            ->leftJoin('d.createdBy', 'cb')
            ->andWhere('b.agency = :agency')
            ->setParameter('agency', $agency)
            ->orderBy('d.expiredAt', 'ASC');

        if (null !== $docTypeFilter && '' !== $docTypeFilter) {
            $qb->andWhere('LOWER(d.type) LIKE :docType')
                ->setParameter('docType', '%' . mb_strtolower($docTypeFilter) . '%');
        }

        if ('valid' === $statusFilter) {
            $qb->andWhere('d.expiredAt >= :today')
                ->setParameter('today', $today, Types::DATE_IMMUTABLE);
        } elseif ('expired' === $statusFilter) {
            $qb->andWhere('d.expiredAt < :today')
                ->setParameter('today', $today, Types::DATE_IMMUTABLE);
        }

        /** @var list<BusDocument> $docs */
        $docs = $qb->getQuery()->getResult();

        $documents = [];
        foreach ($docs as $doc) {
            $bus = $doc->getBus();
            $expiredAt = $doc->getExpiredAt();
            $isValid = null !== $expiredAt && $expiredAt >= $today;

            $documents[] = [
                'id'              => (int) $doc->getId(),
                'busBrand'        => (string) ($bus?->getBrand() ?? ''),
                'busModel'        => (string) ($bus?->getModel() ?? ''),
                'busPlate'        => (string) ($bus?->getPlateNumber() ?? ''),
                'type'            => (string) $doc->getType(),
                'referenceNumber' => $doc->getReferenceNumber(),
                'issuedAt'        => $doc->getIssuedAt(),
                'expiredAt'       => $expiredAt,
                'status'          => $isValid ? 'valid' : 'expired',
                'updatedBy'       => (string) ($doc->getUpdatedBy()?->getFullName() ?? $doc->getCreatedBy()?->getFullName() ?? '-'),
            ];
        }

        $rawTypes = $this->em->createQueryBuilder()
            ->select('DISTINCT d.type AS docType')
            ->from(BusDocument::class, 'd')
            ->join('d.bus', 'b')
            ->andWhere('b.agency = :agency')
            ->andWhere('d.type IS NOT NULL')
            ->setParameter('agency', $agency)
            ->getQuery()
            ->getSingleColumnResult();

        $typesSet = [];
        foreach ($rawTypes as $rt) {
            $clean = trim((string) $rt);
            if ('' !== $clean) {
                $normKey = mb_strtolower($clean);
                if (!isset($typesSet[$normKey])) {
                    $typesSet[$normKey] = mb_convert_case($normKey, MB_CASE_TITLE, 'UTF-8');
                }
            }
        }
        $typesList = array_values($typesSet);
        sort($typesList, SORT_NATURAL | SORT_FLAG_CASE);


        return [
            'current_type'     => 'document',
            'current_doc_type' => $docTypeFilter ?? '',
            'current_status'   => $statusFilter ?? '',
            'branches_list'    => $branchesList,
            'documents'        => $documents,
            'types_list'       => $typesList,
            'date_from'        => $today->modify('first day of January this year')->format('Y-m-d'),
            'date_to'          => $today->modify('last day of December this year')->format('Y-m-d'),
            'current_branch'   => '',
        ];
    }

    /**
     * Fiche détaillée et traçabilité d'un document de bord.
     *
     * @return array<string, mixed>|null
     */
    public function getDocumentDetails(Agency $agency, int $documentId): ?array
    {
        /** @var BusDocument|null $doc */
        $doc = $this->em->createQueryBuilder()
            ->select('d', 'b', 'cb', 'ub')
            ->from(BusDocument::class, 'd')
            ->join('d.bus', 'b')
            ->leftJoin('d.createdBy', 'cb')
            ->leftJoin('d.updatedBy', 'ub')
            ->andWhere('b.agency = :agency')
            ->andWhere('d.id = :id')
            ->setParameter('agency', $agency)
            ->setParameter('id', $documentId)
            ->getQuery()
            ->getOneOrNullResult();

        if (!$doc instanceof BusDocument) {
            return null;
        }

        $today = (new \DateTimeImmutable())->setTime(0, 0);
        $expiredAt = $doc->getExpiredAt();
        $isValid = null !== $expiredAt && $expiredAt >= $today;
        $bus = $doc->getBus();

        return [
            'id'              => (int) $doc->getId(),
            'code' => (string) $doc->getCode(),
            'busBrand'        => (string) ($bus?->getBrand() ?? ''),
            'busModel'        => (string) ($bus?->getModel() ?? ''),
            'busPlate'        => (string) ($bus?->getPlateNumber() ?? ''),
            'type'            => (string) $doc->getType(),
            'referenceNumber' => $doc->getReferenceNumber(),
            'issuedAt'        => $doc->getIssuedAt(),
            'expiredAt'       => $expiredAt,
            'status'          => $isValid ? 'valid' : 'expired',
            'updatedAt'       => $doc->getUpdatedAt() ?? $doc->getCreatedAt(),
            'createdAt'       => $doc->getCreatedAt(),
            'createdBy'       => (string) ($doc->getCreatedBy()?->getFullName() ?? '-'),
            'url'             => $doc->getUrl(),
        ];
    }
}
