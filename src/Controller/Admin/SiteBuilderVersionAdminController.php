<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\SiteBuilderVersion;
use App\Repository\PageRepository;
use App\Repository\SiteBuilderVersionRepository;
use App\Service\SiteBuilderVersionManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/admin/site-builder/versions')]
final class SiteBuilderVersionAdminController extends AbstractController
{
    private const MAX_PAYLOAD_BYTES = 16 * 1024 * 1024;

    public function __construct(
        private readonly SiteBuilderVersionRepository $versionRepository,
        private readonly PageRepository $pageRepository,
        private readonly SiteBuilderVersionManager $versionManager,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('', name: 'api_admin_site_builder_versions_index', methods: ['GET'])]
    public function index(): JsonResponse
    {
        $slugs = $this->pageSlugs();
        $liveUpdatedAt = $this->versionManager->liveUpdatedAt();

        return $this->json([
            'items' => array_map(fn (array $row): array => $this->summary(
                $row['id'],
                $row['status'],
                $row['label'],
                $row['author'],
                $row['source'],
                $row['pageIds'],
                $row['baseUpdatedAt'],
                $row['previewToken'],
                $row['createdAt'],
                $row['updatedAt'],
                $row['publishedAt'],
                $slugs,
                $liveUpdatedAt,
            ), $this->versionRepository->findSummaries()),
        ]);
    }

    #[Route('', name: 'api_admin_site_builder_versions_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $content = $this->readContent($request);
        if ($content instanceof JsonResponse) {
            return $content;
        }

        [$payload, $projectJson, $exports] = $content;
        $source = ($payload->source ?? null) === SiteBuilderVersion::SOURCE_MCP ? SiteBuilderVersion::SOURCE_MCP : SiteBuilderVersion::SOURCE_EDITOR;

        $version = (new SiteBuilderVersion($projectJson, $exports, $this->author(), $source))
            ->setLabel(is_string($payload->label ?? null) ? $payload->label : null)
            ->setBaseUpdatedAt(is_string($payload->baseUpdatedAt ?? null) ? $payload->baseUpdatedAt : null);

        $this->entityManager->persist($version);
        $this->entityManager->flush();

        return $this->json($this->versionSummary($version), Response::HTTP_CREATED);
    }

    #[Route('/{id}', name: 'api_admin_site_builder_versions_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(int $id): JsonResponse
    {
        $version = $this->versionRepository->find($id);
        if ($version === null) {
            return $this->notFound();
        }

        // Le projet reste un texte JSON : le décoder en tableau PHP abîmerait ses objets vides.
        return JsonResponse::fromJsonString(json_encode([
            ...$this->versionSummary($version),
            'project' => json_decode($version->getProject(), false, 512, JSON_THROW_ON_ERROR),
            'pages' => (object) $version->getExports(),
        ], JSON_THROW_ON_ERROR));
    }

    #[Route('/{id}', name: 'api_admin_site_builder_versions_update', requirements: ['id' => '\d+'], methods: ['PUT'])]
    public function update(int $id, Request $request): JsonResponse
    {
        $version = $this->versionRepository->find($id);
        if ($version === null) {
            return $this->notFound();
        }

        if (!$version->isDraft()) {
            return $this->json(['error' => 'Seul un brouillon peut être modifié.'], Response::HTTP_CONFLICT);
        }

        $content = $this->readContent($request);
        if ($content instanceof JsonResponse) {
            return $content;
        }

        [$payload, $projectJson, $exports] = $content;
        $version->replaceContent($projectJson, $exports);
        if (property_exists($payload, 'label')) {
            $version->setLabel(is_string($payload->label) ? $payload->label : null);
        }
        if (is_string($payload->baseUpdatedAt ?? null)) {
            $version->setBaseUpdatedAt($payload->baseUpdatedAt);
        }

        $this->entityManager->flush();

        return $this->json($this->versionSummary($version));
    }

    #[Route('/{id}/publish', name: 'api_admin_site_builder_versions_publish', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function publish(int $id, Request $request): JsonResponse
    {
        $version = $this->versionRepository->find($id);
        if ($version === null) {
            return $this->notFound();
        }

        if ($version->isPublished()) {
            return $this->json(['error' => 'Cette version est déjà en ligne.'], Response::HTTP_CONFLICT);
        }

        $force = false;
        if ($request->getContent() !== '') {
            try {
                $force = ($request->toArray()['force'] ?? false) === true;
            } catch (\JsonException) {
                return $this->json(['error' => 'Invalid JSON body.'], Response::HTTP_BAD_REQUEST);
            }
        }

        $result = $this->versionManager->publish($version, $force);
        if ($result === null) {
            return $this->json(
                ['error' => 'Le site a été modifié depuis la création de ce brouillon. Repartez du site actuel, ou publiez avec force pour écraser ces modifications.'],
                Response::HTTP_CONFLICT
            );
        }

        return $this->json([
            ...$this->versionSummary($version),
            'liveUpdatedAt' => $result['project']->getUpdatedAt()->format(DATE_ATOM),
            'slugs' => $result['slugs'],
        ]);
    }

    #[Route('/{id}', name: 'api_admin_site_builder_versions_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    public function delete(int $id): JsonResponse
    {
        $version = $this->versionRepository->find($id);
        if ($version === null) {
            return $this->notFound();
        }

        if ($version->isPublished()) {
            return $this->json(['error' => 'La version en ligne ne peut pas être supprimée.'], Response::HTTP_CONFLICT);
        }

        $this->entityManager->remove($version);
        $this->entityManager->flush();

        return $this->json(['success' => true]);
    }

    /** @return array{0: \stdClass, 1: string, 2: array<int, array{html: string, css: string}>}|JsonResponse */
    private function readContent(Request $request): array|JsonResponse
    {
        if (strlen($request->getContent()) > self::MAX_PAYLOAD_BYTES) {
            return $this->json(['error' => 'Le projet est trop volumineux.'], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }

        try {
            $payload = json_decode($request->getContent(), false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->json(['error' => 'Invalid JSON body.'], Response::HTTP_BAD_REQUEST);
        }

        if (!$payload instanceof \stdClass || !($payload->project ?? null) instanceof \stdClass) {
            return $this->json(['error' => 'Le champ project est obligatoire.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $exports = $this->versionManager->sanitizeExports($payload->pages ?? null);
        } catch (\InvalidArgumentException $exception) {
            return $this->json(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return [$payload, json_encode($payload->project, JSON_THROW_ON_ERROR), $exports];
    }

    private function author(): string
    {
        return $this->getUser()?->getUserIdentifier() ?? 'inconnu';
    }

    private function notFound(): JsonResponse
    {
        return $this->json(['error' => 'Version introuvable.'], Response::HTTP_NOT_FOUND);
    }

    /** @return array<int, string> */
    private function pageSlugs(): array
    {
        $slugs = [];
        foreach ($this->pageRepository->findAll() as $page) {
            $slugs[(int) $page->getId()] = $page->getSlug();
        }

        return $slugs;
    }

    /** @return array<string, mixed> */
    private function versionSummary(SiteBuilderVersion $version): array
    {
        return $this->summary(
            (int) $version->getId(),
            $version->getStatus(),
            $version->getLabel(),
            $version->getAuthor(),
            $version->getSource(),
            $version->getPageIds(),
            $version->getBaseUpdatedAt(),
            $version->getPreviewToken(),
            $version->getCreatedAt(),
            $version->getUpdatedAt(),
            $version->getPublishedAt(),
            $this->pageSlugs(),
            $this->versionManager->liveUpdatedAt(),
        );
    }

    /**
     * @param list<int>          $pageIds
     * @param array<int, string> $slugs
     *
     * @return array<string, mixed>
     */
    private function summary(
        int $id,
        string $status,
        ?string $label,
        string $author,
        string $source,
        array $pageIds,
        ?string $baseUpdatedAt,
        string $previewToken,
        \DateTimeImmutable $createdAt,
        \DateTimeImmutable $updatedAt,
        ?\DateTimeImmutable $publishedAt,
        array $slugs,
        ?string $liveUpdatedAt,
    ): array {
        return [
            'id' => $id,
            'status' => $status,
            'label' => $label,
            'author' => $author,
            'source' => $source,
            'pages' => array_values(array_filter(array_map(
                static fn (int $pageId): ?array => isset($slugs[$pageId]) ? ['id' => $pageId, 'slug' => $slugs[$pageId]] : null,
                $pageIds,
            ))),
            // Un brouillon périmé part d'un site qui a changé depuis : le publier écraserait ces changements.
            'stale' => $status === SiteBuilderVersion::STATUS_DRAFT && $baseUpdatedAt !== $liveUpdatedAt,
            'previewToken' => $previewToken,
            'createdAt' => $createdAt->format(DATE_ATOM),
            'updatedAt' => $updatedAt->format(DATE_ATOM),
            'publishedAt' => $publishedAt?->format(DATE_ATOM),
        ];
    }
}
