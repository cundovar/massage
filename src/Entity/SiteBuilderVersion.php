<?php

namespace App\Entity;

use App\Repository\SiteBuilderVersionRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * A snapshot of the GrapesJS project with the pages exported from it.
 *
 * A draft is not visible on the public site. Publishing it replaces the live
 * project and archives the version published before it.
 */
#[ORM\Entity(repositoryClass: SiteBuilderVersionRepository::class)]
#[ORM\Index(name: 'idx_site_builder_version_status', columns: ['status'])]
#[ORM\UniqueConstraint(name: 'uniq_site_builder_version_preview_token', columns: ['preview_token'])]
class SiteBuilderVersion
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_PUBLISHED = 'published';
    public const STATUS_ARCHIVED = 'archived';

    public const SOURCE_EDITOR = 'editor';
    public const SOURCE_MCP = 'mcp';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 16)]
    private string $status = self::STATUS_DRAFT;

    #[ORM\Column(length: 160, nullable: true)]
    private ?string $label = null;

    #[ORM\Column(length: 180)]
    private string $author;

    #[ORM\Column(length: 16)]
    private string $source;

    /** Raw JSON text, for the same reason as SiteBuilderProject::$project. */
    #[ORM\Column(type: 'text', length: 4294967295)]
    private string $project;

    /** Raw JSON object: page id => {html, css}, already sanitized. */
    #[ORM\Column(type: 'text', length: 4294967295)]
    private string $exports;

    /**
     * Ids of the exported pages, readable without loading the exports.
     *
     * @var list<int>
     */
    #[ORM\Column(type: 'json')]
    private array $pageIds = [];

    /** Update date of the live project this draft was built from. */
    #[ORM\Column(length: 40, nullable: true)]
    private ?string $baseUpdatedAt = null;

    #[ORM\Column(length: 64)]
    private string $previewToken;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $publishedAt = null;

    /** @param array<int, array{html: string, css: string}> $exports */
    public function __construct(string $project, array $exports, string $author, string $source)
    {
        $this->author = $author;
        $this->source = $source;
        $this->previewToken = bin2hex(random_bytes(24));
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
        $this->project = $project;
        $this->setExports($exports);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function isPublished(): bool
    {
        return $this->status === self::STATUS_PUBLISHED;
    }

    public function markPublished(): self
    {
        $this->status = self::STATUS_PUBLISHED;
        $this->publishedAt = new \DateTimeImmutable();

        return $this;
    }

    public function markArchived(): self
    {
        $this->status = self::STATUS_ARCHIVED;

        return $this;
    }

    public function getLabel(): ?string
    {
        return $this->label;
    }

    public function setLabel(?string $label): self
    {
        $label = $label !== null ? trim($label) : null;
        $this->label = $label === null || $label === '' ? null : mb_substr($label, 0, 160);

        return $this;
    }

    public function getAuthor(): string
    {
        return $this->author;
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function getProject(): string
    {
        return $this->project;
    }

    /** @param array<int, array{html: string, css: string}> $exports */
    public function replaceContent(string $project, array $exports): self
    {
        $this->project = $project;
        $this->setExports($exports);
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    /** @return array<int, array{html: string, css: string}> */
    public function getExports(): array
    {
        /** @var array<int, array{html: string, css: string}> $exports */
        $exports = json_decode($this->exports, true, 8, JSON_THROW_ON_ERROR);

        return $exports;
    }

    /** @return list<int> */
    public function getPageIds(): array
    {
        return $this->pageIds;
    }

    public function getBaseUpdatedAt(): ?string
    {
        return $this->baseUpdatedAt;
    }

    public function setBaseUpdatedAt(?string $baseUpdatedAt): self
    {
        $this->baseUpdatedAt = $baseUpdatedAt;

        return $this;
    }

    public function getPreviewToken(): string
    {
        return $this->previewToken;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getPublishedAt(): ?\DateTimeImmutable
    {
        return $this->publishedAt;
    }

    /** @param array<int, array{html: string, css: string}> $exports */
    private function setExports(array $exports): void
    {
        $this->exports = json_encode((object) $exports, JSON_THROW_ON_ERROR);
        $this->pageIds = array_map('intval', array_keys($exports));
    }
}
