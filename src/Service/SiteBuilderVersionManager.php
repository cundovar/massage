<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Page;
use App\Entity\SiteBuilderProject;
use App\Entity\SiteBuilderVersion;
use App\Repository\PageRepository;
use App\Repository\SiteBuilderProjectRepository;
use App\Repository\SiteBuilderVersionRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Moves the GrapesJS project between its draft, published and archived versions.
 */
final class SiteBuilderVersionManager
{
    /** Older archives are deleted: each version holds a full copy of the project. */
    private const KEPT_ARCHIVES = 30;

    public function __construct(
        private readonly SiteBuilderProjectRepository $projectRepository,
        private readonly SiteBuilderVersionRepository $versionRepository,
        private readonly PageRepository $pageRepository,
        private readonly PageContentSanitizer $sanitizer,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Checks and sanitizes the pages exported by GrapesJS.
     *
     * @return array<int, array{html: string, css: string}>
     *
     * @throws \InvalidArgumentException with a message meant for the user
     */
    public function sanitizeExports(mixed $exports): array
    {
        if ($exports === null) {
            return [];
        }

        if (!$exports instanceof \stdClass) {
            throw new \InvalidArgumentException('Le champ pages est invalide.');
        }

        $sanitized = [];
        foreach (get_object_vars($exports) as $pageId => $export) {
            $page = $this->pageRepository->find((int) $pageId);
            if ($page === null) {
                throw new \InvalidArgumentException(sprintf('Page %s introuvable.', $pageId));
            }

            if (!$export instanceof \stdClass || !is_string($export->html ?? null) || !is_string($export->css ?? null)) {
                throw new \InvalidArgumentException(sprintf('Export invalide pour la page "%s".', $page->getSlug()));
            }

            if (!$this->sanitizer->isCssAllowed($export->css)) {
                throw new \InvalidArgumentException(sprintf('CSS non autorisé sur la page "%s".', $page->getSlug()));
            }

            $sanitized[(int) $page->getId()] = ['html' => $this->sanitizer->sanitizeHtml($export->html), 'css' => $export->css];
        }

        return $sanitized;
    }

    /**
     * Saves the project of the editor and puts the given pages online, as the editor has always done.
     * The result is kept as the published version, so that it can be restored later.
     *
     * @param array<int, array{html: string, css: string}> $exports
     *
     * @return array{project: SiteBuilderProject, slugs: list<string>}|null null when the project changed since $expectedUpdatedAt
     */
    public function saveLive(string $projectJson, array $exports, ?string $expectedUpdatedAt, string $author): ?array
    {
        $result = $this->entityManager->wrapInTransaction(function () use ($projectJson, $exports, $expectedUpdatedAt, $author): ?array {
            $project = $this->projectRepository->findMainForUpdate();
            if ($project?->getUpdatedAt()->format(DATE_ATOM) !== $expectedUpdatedAt) {
                return null;
            }

            if ($exports !== []) {
                $this->archiveLiveState($project);
            }

            $project = $this->replaceLiveProject($project, $projectJson);
            $slugs = $this->applyExports($exports);

            if ($exports !== []) {
                $version = (new SiteBuilderVersion($projectJson, $exports, $author, SiteBuilderVersion::SOURCE_EDITOR))->markPublished();
                $this->entityManager->persist($version);
            }

            return ['project' => $project, 'slugs' => $slugs];
        });

        if ($result !== null && $exports !== []) {
            $this->pruneArchives();
        }

        return $result;
    }

    /**
     * Puts a draft online, or restores an archived version.
     *
     * @return array{project: SiteBuilderProject, slugs: list<string>}|null null when the live project changed since the draft was started
     */
    public function publish(SiteBuilderVersion $version, bool $force): ?array
    {
        $result = $this->entityManager->wrapInTransaction(function () use ($version, $force): ?array {
            $project = $this->projectRepository->findMainForUpdate();

            if ($version->isDraft() && !$force && $project?->getUpdatedAt()->format(DATE_ATOM) !== $version->getBaseUpdatedAt()) {
                return null;
            }

            $this->archiveLiveState($project);
            $project = $this->replaceLiveProject($project, $version->getProject());
            $slugs = $this->applyExports($version->getExports());
            $version->markPublished();

            return ['project' => $project, 'slugs' => $slugs];
        });

        if ($result !== null) {
            $this->pruneArchives();
        }

        return $result;
    }

    public function liveUpdatedAt(): ?string
    {
        return $this->projectRepository->findMain()?->getUpdatedAt()->format(DATE_ATOM);
    }

    private function pruneArchives(): void
    {
        foreach ($this->versionRepository->findArchivedIdsBeyond(self::KEPT_ARCHIVES) as $id) {
            $this->entityManager->remove($this->entityManager->getReference(SiteBuilderVersion::class, $id));
        }
        $this->entityManager->flush();
    }

    /**
     * Archives the version currently online. Sites published before versions existed
     * have none: their live pages are captured first, so that they can be restored too.
     */
    private function archiveLiveState(?SiteBuilderProject $project): void
    {
        $published = $this->versionRepository->findPublished();
        if ($published !== null) {
            $published->markArchived();

            return;
        }

        if ($project === null) {
            return;
        }

        $exports = [];
        foreach ($this->pageRepository->findAll() as $page) {
            if ($page->isPublishedInBuilder()) {
                $exports[(int) $page->getId()] = ['html' => (string) $page->getHtml(), 'css' => (string) $page->getCss()];
            }
        }

        if ($exports === []) {
            return;
        }

        $snapshot = (new SiteBuilderVersion($project->getProject(), $exports, 'système', SiteBuilderVersion::SOURCE_EDITOR))
            ->setLabel('Site en ligne avant les versions')
            ->markArchived();
        $this->entityManager->persist($snapshot);
    }

    private function replaceLiveProject(?SiteBuilderProject $project, string $projectJson): SiteBuilderProject
    {
        if ($project === null) {
            $project = new SiteBuilderProject($projectJson);
            $this->entityManager->persist($project);

            return $project;
        }

        return $project->replaceProject($projectJson);
    }

    /**
     * @param array<int, array{html: string, css: string}> $exports
     *
     * @return list<string> slugs of the pages put online
     */
    private function applyExports(array $exports): array
    {
        $slugs = [];
        foreach ($exports as $pageId => $export) {
            $page = $this->pageRepository->find($pageId);
            // Une page supprimée depuis la création de la version n'est pas recréée.
            if ($page instanceof Page) {
                $page->setHtml($export['html'])->setCss($export['css'])->setUpdatedAt(new \DateTimeImmutable());
                $slugs[] = $page->getSlug();
            }
        }

        return $slugs;
    }
}
