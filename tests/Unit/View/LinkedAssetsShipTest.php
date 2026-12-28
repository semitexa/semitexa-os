<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\View;

use Composer\InstalledVersions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A page of the OS may link only to files that come with it: its own, or those of a package it
 * requires. The shell and the sign-in pages linked to a skin that one project kept in its own
 * `src/skins`, and every other install answered 404 for it.
 */
final class LinkedAssetsShipTest extends TestCase
{
    private const PACKAGE = __DIR__ . '/../../..';

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function linkedAssets(): iterable
    {
        foreach (self::templates() as $template => $source) {
            foreach (self::links($source) as [$path, $module]) {
                yield "{$template}: {$path} of {$module}" => [$template, $path, $module];
            }
        }
    }

    #[Test]
    #[DataProvider('linkedAssets')]
    public function a_linked_file_ships_with_the_os_or_a_package_it_requires(string $template, string $path, string $module): void
    {
        $root = self::PACKAGE;
        if ($module !== 'os') {
            $package = 'semitexa/' . $module;
            self::assertContains($package, self::required(), "{$template} links to {$path} of '{$module}', which no package the OS requires serves.");
            $root = (string) InstalledVersions::getInstallPath($package);
        }

        self::assertFileExists("{$root}/src/Application/Static/{$path}", "{$template} links to it.");
    }

    #[Test]
    public function the_pages_named_in_the_defect_are_among_those_read(): void
    {
        $read = array_unique(array_column(iterator_to_array(self::linkedAssets(), false), 0));

        foreach (['shell.html.twig', 'login.html.twig', 'signup.html.twig'] as $page) {
            self::assertContains($page, $read);
        }
    }

    /** platform-ui styles every page. With no skin linked its colours are the OS's, so nothing of it is left without one. */
    #[Test]
    public function every_page_of_the_os_brings_the_colours_the_kit_reads(): void
    {
        $tokens = (string) file_get_contents(self::PACKAGE . '/src/Application/Static/css/tokens.css');
        foreach (['--ui-surface-page', '--ui-text-primary', '--ui-accent-brand', '--ui-border-subtle'] as $colour) {
            self::assertMatchesRegularExpression('/^\s*' . $colour . ':\s*var\(--/m', $tokens);
        }

        $pages = 0;
        foreach (self::templates() as $template => $source) {
            if (str_contains($source, '<html')) {
                self::assertContains(['css/tokens.css', 'os'], self::links($source), $template);
                ++$pages;
            }
        }
        self::assertGreaterThan(3, $pages);
    }

    #[Test]
    public function either_quote_makes_a_link_and_a_comment_makes_none(): void
    {
        self::assertSame(
            [['a.css', 'os'], ['b.css', 'theme'], ['c.css', 'os']],
            self::links("{{ asset('a.css', 'os') }} {{ asset( \"b.css\" , \"theme\" ) }} {# {{ asset('gone.css', 'os') }}\n #} {{ asset(\"c.css\", 'os') }}"),
        );
    }

    /**
     * @return list<array{string, string}> the path and the module of each asset() that the page renders
     */
    private static function links(string $source): array
    {
        $rendered = (string) preg_replace('/\{#.*?#\}/s', '', $source);
        preg_match_all('/\basset\(\s*([\'"])(?<path>.+?)\1\s*,\s*([\'"])(?<module>.+?)\3/', $rendered, $links, PREG_SET_ORDER);

        return array_map(static fn (array $link): array => [$link['path'], $link['module']], $links);
    }

    /**
     * @return array<string, string> source by name
     */
    private static function templates(): array
    {
        $root = self::PACKAGE . '/src/Application/View/templates';
        $templates = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        /** @var \SplFileInfo $file */
        foreach ($files as $file) {
            if (str_ends_with($file->getFilename(), '.twig')) {
                $source = file_get_contents($file->getPathname());
                self::assertIsString($source, $file->getPathname() . ' cannot be read');
                $templates[substr($file->getPathname(), strlen($root) + 1)] = $source;
            }
        }

        return $templates;
    }

    /**
     * @return list<string> the names of the packages
     */
    private static function required(): array
    {
        $composer = json_decode((string) file_get_contents(self::PACKAGE . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);

        return is_array($composer) && is_array($composer['require'] ?? null) ? array_map(strval(...), array_keys($composer['require'])) : [];
    }
}
