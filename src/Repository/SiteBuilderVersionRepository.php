<?php

namespace App\Repository;

use App\Entity\SiteBuilderVersion;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SiteBuilderVersion>
 */
class SiteBuilderVersionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SiteBuilderVersion::class);
    }

    /**
     * Lists the versions without their project and exports, which can weigh several megabytes each.
     *
     * @return list<array<string, mixed>>
     */
    public function findSummaries(): array
    {
        return $this->createQueryBuilder('version')
            ->select(
                'version.id',
                'version.status',
                'version.label',
                'version.author',
                'version.source',
                'version.pageIds',
                'version.baseUpdatedAt',
                'version.previewToken',
                'version.createdAt',
                'version.updatedAt',
                'version.publishedAt',
            )
            ->orderBy('version.id', 'DESC')
            ->getQuery()
            ->getArrayResult();
    }

    public function findPublished(): ?SiteBuilderVersion
    {
        return $this->findOneBy(['status' => SiteBuilderVersion::STATUS_PUBLISHED], ['id' => 'DESC']);
    }

    public function findOneByPreviewToken(string $token): ?SiteBuilderVersion
    {
        return $this->findOneBy(['previewToken' => $token]);
    }

    /**
     * Ids of the archived versions beyond the most recent ones.
     *
     * @return list<int>
     */
    public function findArchivedIdsBeyond(int $kept): array
    {
        $ids = $this->createQueryBuilder('version')
            ->select('version.id')
            ->where('version.status = :status')
            ->setParameter('status', SiteBuilderVersion::STATUS_ARCHIVED)
            ->orderBy('version.id', 'DESC')
            ->setFirstResult($kept)
            ->setMaxResults(1000)
            ->getQuery()
            ->getSingleColumnResult();

        return array_map('intval', $ids);
    }
}
