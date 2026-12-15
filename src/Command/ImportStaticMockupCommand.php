<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Media;
use App\Entity\Page;
use App\Entity\SiteBuilderProject;
use App\Repository\MediaRepository;
use App\Repository\PageRepository;
use App\Repository\SiteBuilderProjectRepository;
use App\Service\PageContentSanitizer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Importe la maquette statique « fichier-mix » (HTML + style.css + images/) comme pages GrapesJS :
 * chaque page est publiée (Page.html / Page.css) et ajoutée au projet de l'éditeur, où elle reste modifiable.
 */
#[AsCommand(
    name: 'app:pages:import-mockup',
    description: 'Importe les pages de la maquette statique fichier-mix comme pages GrapesJS',
)]
final class ImportStaticMockupCommand extends Command
{
    /** Fichier de la maquette => page du site. `path` sert à réécrire les liens entre pages. */
    private const PAGES = [
        'index.html' => ['slug' => 'home', 'path' => '/', 'navTitle' => null, 'showInNav' => false, 'navOrder' => 6],
        'reflexologie-plantaire.html' => ['slug' => 'floxologie-plantaire', 'path' => '/floxologie-plantaire', 'navTitle' => 'Réflexologie plantaire', 'showInNav' => true, 'navOrder' => 0],
        'massage-ayurvedique.html' => ['slug' => 'ayuveda', 'path' => '/ayuveda', 'navTitle' => 'Massage ayurvédique', 'showInNav' => true, 'navOrder' => 1],
        'kobido.html' => ['slug' => 'kobido', 'path' => '/kobido', 'navTitle' => 'Kobido', 'showInNav' => true, 'navOrder' => 2],
        'entreprise.html' => ['slug' => 'entreprise', 'path' => '/entreprise', 'navTitle' => 'Entreprise', 'showInNav' => true, 'navOrder' => 3],
        'a-propos.html' => ['slug' => 'about', 'path' => '/a-propos', 'navTitle' => 'À propos', 'showInNav' => true, 'navOrder' => 4],
        'contact.html' => ['slug' => 'contact', 'path' => '/contact', 'navTitle' => 'Contact', 'showInNav' => true, 'navOrder' => 5],
    ];

    /** Variables de la maquette => variables du thème du site (suivent le mode sombre et le thème choisi). */
    private const CSS_VARIABLES = [
        '--base' => 'var(--background)',
        '--surface' => 'var(--background-alt)',
        '--band' => 'var(--band)',
        '--card' => 'var(--card-bg)',
        '--text' => 'var(--text-primary)',
        '--muted' => 'var(--text-secondary)',
        '--gold' => 'var(--primary-start)',
        '--gold-text' => 'var(--accent-text)',
        '--on-gold' => 'var(--btn-text)',
        '--sage' => 'var(--band-strong)',
        '--sage-band' => 'var(--band-strong)',
        '--on-band' => 'var(--on-band-strong)',
        '--band-muted' => 'var(--band-strong-muted)',
        '--line' => 'var(--card-border)',
        '--shadow' => 'rgba(var(--photo-shade), .14)',
        '--serif' => 'var(--font-heading)',
        '--caps' => 'var(--font-caps)',
        '--body' => 'var(--font-body)',
    ];

    /**
     * Règles de la maquette non reprises : en-tête, menu mobile et pied de page sont ceux du site,
     * le formulaire de contact et la carte sont les blocs dynamiques du site.
     */
    private const SKIPPED_CLASSES = ['nav', 'logo', 'menu', 'icon-btn', 'burger', 'mobile-menu', 'footer', 'map', 'field', 'form', 'contact', 'info', 'pill'];

    private const IMAGE_PREFIX = 'mix-';

    public function __construct(
        private readonly PageRepository $pageRepository,
        private readonly MediaRepository $mediaRepository,
        private readonly SiteBuilderProjectRepository $projectRepository,
        private readonly PageContentSanitizer $sanitizer,
        private readonly EntityManagerInterface $entityManager,
        #[Autowire('%kernel.project_dir%/public/images')]
        private readonly string $imagesDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('directory', InputArgument::REQUIRED, 'Dossier de la maquette (contient index.html, style.css, images/)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Affiche ce qui serait importé sans rien écrire')
            ->addOption('replace-project', null, InputOption::VALUE_NONE, 'Remplace le projet GrapesJS existant (l\'ancien est gardé comme version précédente)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $directory = rtrim((string) $input->getArgument('directory'), '/');
        $dryRun = (bool) $input->getOption('dry-run');

        if (!is_file($directory.'/style.css')) {
            $io->error(sprintf('style.css introuvable dans %s', $directory));

            return Command::FAILURE;
        }

        $existingProject = $this->projectRepository->findMain();
        if ($existingProject !== null && !$input->getOption('replace-project')) {
            $io->error('Un projet GrapesJS existe déjà. Relancez avec --replace-project pour le remplacer (l\'ancien reste en version précédente).');

            return Command::FAILURE;
        }

        $rules = $this->parseCss((string) file_get_contents($directory.'/style.css'));
        $css = $this->rulesToCss($rules);
        if (!$this->sanitizer->isCssAllowed($css)) {
            $io->error('Le CSS de la maquette contient une construction refusée par le site.');

            return Command::FAILURE;
        }

        $imported = [];
        foreach (self::PAGES as $file => $target) {
            $path = $directory.'/'.$file;
            if (!is_file($path)) {
                $io->warning(sprintf('%s absent : page « %s » ignorée.', $file, $target['slug']));
                continue;
            }

            $source = (string) file_get_contents($path);
            $imported[$file] = $target + [
                'html' => $this->sanitizer->sanitizeHtml($this->extractBody($source, $file)),
                'title' => $this->extractTag($source, '/<title>(.*?)<\/title>/s'),
                'description' => $this->extractTag($source, '/<meta name="description" content="(.*?)"/s'),
            ];
        }

        $images = glob($directory.'/images/*.{jpg,jpeg,png,webp}', GLOB_BRACE) ?: [];

        $io->table(
            ['Fichier', 'Page', 'Menu', 'HTML (octets)'],
            array_map(
                static fn (string $file, array $page): array => [$file, $page['slug'], $page['showInNav'] ? $page['navOrder'].' · '.$page['navTitle'] : '—', strlen($page['html'])],
                array_keys($imported),
                $imported,
            ),
        );
        $io->writeln(sprintf('%d règles CSS reprises, %d images.', count($rules), count($images)));

        if ($dryRun) {
            $io->note('Simulation : rien n\'a été écrit.');

            return Command::SUCCESS;
        }

        foreach ($images as $image) {
            $this->importImage($image);
        }

        $projectPages = [];
        foreach ($imported as $page) {
            $entity = $this->pageRepository->findOneBy(['slug' => $page['slug']]) ?? (new Page())->setSlug($page['slug']);
            $entity
                ->setTitle($page['navTitle'] ?? 'Accueil')
                ->setMetaTitle($page['title'])
                ->setMetaDescription($page['description'])
                ->setNavTitle($page['navTitle'])
                ->setShowInNav($page['showInNav'])
                ->setNavOrder($page['navOrder'])
                ->setHtml($page['html'])
                ->setCss($css)
                ->setUpdatedAt(new \DateTimeImmutable());
            $this->entityManager->persist($entity);
            $this->entityManager->flush();

            // L'éditeur relie une page GrapesJS à une page du site par son identifiant en base.
            $id = (string) $entity->getId();
            $projectPages[] = ['id' => $id, 'name' => $id, 'component' => $page['html']];
        }

        $project = json_encode(
            ['assets' => [], 'styles' => $this->rulesToProjectStyles($rules), 'pages' => $projectPages, 'symbols' => []],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );

        if ($existingProject !== null) {
            $existingProject->replaceProject($project);
        } else {
            $this->entityManager->persist(new SiteBuilderProject($project));
        }
        $this->entityManager->flush();

        $io->success(sprintf('%d pages importées et publiées, projet GrapesJS écrit.', count($projectPages)));

        return Command::SUCCESS;
    }

    private function extractTag(string $source, string $pattern): ?string
    {
        return preg_match($pattern, $source, $match) === 1
            ? trim(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5))
            : null;
    }

    /** Contenu de <main>, avec liens et images réécrits pour le site. */
    private function extractBody(string $source, string $file): string
    {
        if (preg_match('/<main>(.*)<\/main>/s', $source, $match) !== 1) {
            throw new \RuntimeException(sprintf('Pas de <main> dans %s', $file));
        }

        $html = (string) preg_replace('/<!--.*?-->/s', '', $match[1]);

        // Coordonnées, formulaire et carte : blocs dynamiques du site (réglages du backoffice, envoi réel du formulaire).
        $html = (string) preg_replace('/<section class="contact".*?<\/section>/s', '<section data-dynamic="contact"></section>', $html);
        $html = (string) preg_replace('/<div class="map".*?<\/div>/s', '<section data-dynamic="map"></section>', $html);

        foreach (self::PAGES as $mockupFile => $target) {
            $html = str_replace('href="'.$mockupFile.'"', 'href="'.$target['path'].'"', $html);
        }

        return trim($this->rewriteImages($html));
    }

    private function rewriteImages(string $content): string
    {
        return (string) preg_replace('/(["\'(])images\//', '$1/images/'.self::IMAGE_PREFIX, $content);
    }

    /**
     * @return list<array{media: ?string, selector: string, style: array<string, string>}>
     */
    private function parseCss(string $css): array
    {
        $css = (string) preg_replace('/\/\*.*?\*\//s', '', $css);
        $rules = [];

        foreach ($this->splitBlocks($css) as [$prelude, $body]) {
            if (str_starts_with($prelude, '@media')) {
                $media = trim(substr($prelude, strlen('@media')));
                if (str_contains($media, 'prefers-reduced-motion')) {
                    continue; // déjà géré par le site
                }
                foreach ($this->splitBlocks($body) as [$selector, $declarations]) {
                    $this->addRule($rules, $media, $selector, $declarations);
                }
                continue;
            }

            $this->addRule($rules, null, $prelude, $body);
        }

        return $rules;
    }

    /**
     * @return list<array{0: string, 1: string}> couples (sélecteur ou règle @, contenu entre accolades)
     */
    private function splitBlocks(string $css): array
    {
        $blocks = [];
        $depth = 0;
        $start = 0;
        $prelude = '';

        for ($index = 0, $length = strlen($css); $index < $length; ++$index) {
            if ($css[$index] === '{') {
                if ($depth === 0) {
                    $prelude = trim(substr($css, $start, $index - $start));
                    $start = $index + 1;
                }
                ++$depth;
            } elseif ($css[$index] === '}') {
                --$depth;
                if ($depth === 0) {
                    $blocks[] = [$prelude, substr($css, $start, $index - $start)];
                    $start = $index + 1;
                }
            }
        }

        return $blocks;
    }

    /**
     * @param list<array{media: ?string, selector: string, style: array<string, string>}> $rules
     */
    private function addRule(array &$rules, ?string $media, string $selectorList, string $declarations): void
    {
        $selectors = array_filter(
            array_map(static fn (string $selector): string => (string) preg_replace('/\s+/', ' ', trim($selector)), explode(',', $selectorList)),
            fn (string $selector): bool => $selector !== '' && !$this->isSkippedSelector($selector),
        );
        if ($selectors === []) {
            return;
        }

        $style = [];
        foreach (explode(';', $declarations) as $declaration) {
            $parts = explode(':', $declaration, 2);
            if (count($parts) !== 2 || trim($parts[0]) === '') {
                continue;
            }
            $style[trim($parts[0])] = $this->rewriteValue(trim((string) preg_replace('/\s+/', ' ', $parts[1])));
        }

        foreach ($selectors as $selector) {
            $rules[] = ['media' => $media, 'selector' => $selector, 'style' => $style];
        }
    }

    private function isSkippedSelector(string $selector): bool
    {
        // Réglages globaux et remises à zéro (:root, *, body, h1, a…) : le site a déjà les siens.
        if (!str_starts_with($selector, '.')) {
            return true;
        }

        foreach (self::SKIPPED_CLASSES as $class) {
            if (preg_match('/^\.'.preg_quote($class, '/').'(?![a-z0-9-])/', $selector) === 1) {
                return true;
            }
        }

        return false;
    }

    private function rewriteValue(string $value): string
    {
        $value = (string) preg_replace_callback(
            '/var\((--[a-z-]+)\)/',
            static fn (array $match): string => self::CSS_VARIABLES[$match[1]] ?? $match[0],
            $value,
        );

        return $this->rewriteImages($value);
    }

    /**
     * @param list<array{media: ?string, selector: string, style: array<string, string>}> $rules
     */
    private function rulesToCss(array $rules): string
    {
        $css = '';
        foreach ($rules as $rule) {
            $declarations = implode(';', array_map(static fn (string $property, string $value): string => $property.':'.$value, array_keys($rule['style']), $rule['style']));
            $block = $rule['selector'].'{'.$declarations.'}';
            $css .= ($rule['media'] !== null ? '@media '.$rule['media'].'{'.$block.'}' : $block)."\n";
        }

        return $css;
    }

    /**
     * Règles au format du projet GrapesJS. Une classe seule (avec éventuel :état) est reliée au sélecteur
     * de classe de l'éditeur, pour rester modifiable dans le panneau de styles ; le reste est gardé tel quel.
     *
     * @param list<array{media: ?string, selector: string, style: array<string, string>}> $rules
     *
     * @return list<array<string, mixed>>
     */
    private function rulesToProjectStyles(array $rules): array
    {
        $styles = [];
        foreach ($rules as $rule) {
            $entry = preg_match('/^\.([A-Za-z0-9_-]+)(?::(hover|focus|active))?$/', $rule['selector'], $match) === 1
                ? ['selectors' => [$match[1]]] + (isset($match[2]) ? ['state' => $match[2]] : [])
                : ['selectors' => [], 'selectorsAdd' => $rule['selector']];

            $entry['style'] = $rule['style'];
            if ($rule['media'] !== null) {
                $entry['mediaText'] = $rule['media'];
                $entry['atRuleType'] = 'media';
            }
            $styles[] = $entry;
        }

        return $styles;
    }

    /** Copie une image dans la médiathèque (préfixée pour ne rien écraser) et la déclare si elle est nouvelle. */
    private function importImage(string $source): void
    {
        $filename = self::IMAGE_PREFIX.basename($source);
        $target = $this->imagesDir.'/'.$filename;
        copy($source, $target);

        if ($this->mediaRepository->findOneBy(['filename' => $filename]) !== null) {
            return;
        }

        $size = getimagesize($target) ?: [null, null];
        $this->entityManager->persist(
            (new Media())
                ->setFilename($filename)
                ->setOriginalName(basename($source))
                ->setMimeType((string) (mime_content_type($target) ?: 'image/jpeg'))
                ->setSizeBytes((int) filesize($target))
                ->setWidth($size[0])
                ->setHeight($size[1])
                ->setUploadedAt(new \DateTimeImmutable()),
        );
    }
}
