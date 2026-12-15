<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Repository\PageRepository;
use App\Repository\SiteBuilderVersionRepository;
use App\Service\PublicPageSerializer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Serves a page as it would look once a version is published.
 */
#[Route('/api/preview')]
final class PreviewController extends AbstractController
{
    public function __construct(
        private readonly SiteBuilderVersionRepository $versionRepository,
        private readonly PageRepository $pageRepository,
        private readonly PublicPageSerializer $serializer,
    ) {
    }

    #[Route('/{token}/pages/{slug}', name: 'api_preview_page', requirements: ['token' => '[a-f0-9]{48}'], methods: ['GET'])]
    public function page(string $token, string $slug): JsonResponse
    {
        $version = $this->versionRepository->findOneByPreviewToken($token);
        $page = $version !== null ? $this->pageRepository->findOneBy(['slug' => $slug]) : null;
        if ($version === null || $page === null) {
            return $this->json(['error' => 'Aperçu introuvable.'], Response::HTTP_NOT_FOUND);
        }

        $payload = $this->serializer->serialize($page);
        $export = $version->getExports()[(int) $page->getId()] ?? null;
        if ($export !== null) {
            $payload['html'] = $export['html'];
            $payload['css'] = $export['css'];
        }

        $payload['version'] = [
            'id' => $version->getId(),
            'status' => $version->getStatus(),
            'label' => $version->getLabel(),
            'includesPage' => $export !== null,
        ];

        $response = $this->json($payload);
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
