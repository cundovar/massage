<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Page;

/**
 * Builds the page payload read by the public site.
 */
final class PublicPageSerializer
{
    /** @return array<string, mixed> */
    public function serialize(Page $page): array
    {
        $sections = [];
        foreach ($page->getSections() as $section) {
            if (!$section->isVisible()) {
                continue;
            }

            $sections[$section->getSectionKey()] = [
                'type' => $section->getType(),
                'title' => $section->getTitle(),
                'content' => $section->getContent(),
                'sortOrder' => $section->getSortOrder(),
            ];
        }

        return [
            'slug' => $page->getSlug(),
            'title' => $page->getTitle(),
            'metaTitle' => $page->getMetaTitle(),
            'metaDescription' => $page->getMetaDescription(),
            'html' => $page->getHtml(),
            'css' => $page->getCss(),
            'sections' => $sections,
        ];
    }
}
