<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Page;
use App\Repository\PageRepository;
use App\Repository\SiteBuilderProjectRepository;
use App\Service\SiteBuilderVersionManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/admin/site-builder')]
final class SiteBuilderAdminController extends AbstractController
{
    private const MAX_PAYLOAD_BYTES = 16 * 1024 * 1024;

    public function __construct(
        private readonly SiteBuilderProjectRepository $projectRepository,
        private readonly PageRepository $pageRepository,
        private readonly SiteBuilderVersionManager $versionManager,
    ) {
    }

    #[Route('', name: 'api_admin_site_builder_show', methods: ['GET'])]
    public function show(): JsonResponse
    {
        $project = $this->projectRepository->findMain();

        return JsonResponse::fromJsonString(json_encode([
            'project' => $project !== null ? json_decode($project->getProject(), false, 512, JSON_THROW_ON_ERROR) : null,
            'updatedAt' => $project?->getUpdatedAt()->format(DATE_ATOM),
            'pages' => array_map(fn (Page $page): array => [
                'id' => $page->getId(),
                'slug' => $page->getSlug(),
                'title' => $page->getTitle(),
                'publishedInBuilder' => $page->isPublishedInBuilder(),
            ], $this->pageRepository->findBy([], ['id' => 'ASC'])),
        ], JSON_THROW_ON_ERROR));
    }

    #[Route('', name: 'api_admin_site_builder_update', methods: ['PUT'])]
    public function update(Request $request): JsonResponse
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

        $result = $this->versionManager->saveLive(
            json_encode($payload->project, JSON_THROW_ON_ERROR),
            $exports,
            is_string($payload->updatedAt ?? null) ? $payload->updatedAt : null,
            $this->getUser()?->getUserIdentifier() ?? 'inconnu',
        );

        if ($result === null) {
            return $this->json(
                ['error' => 'Le site a été modifié ailleurs entre-temps. Rechargez avant d\'enregistrer.'],
                Response::HTTP_CONFLICT
            );
        }

        return $this->json([
            'updatedAt' => $result['project']->getUpdatedAt()->format(DATE_ATOM),
            'slugs' => $result['slugs'],
        ]);
    }
}
