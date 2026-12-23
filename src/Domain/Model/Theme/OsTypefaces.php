<?php

declare(strict_types=1);

namespace Semitexa\Os\Domain\Model\Theme;

/**
 * The shell's typefaces, each a CSS font-family list; null keeps the OS's own.
 * With all three given the shell asks no font of another host.
 */
final readonly class OsTypefaces
{
    /**
     * @param ?string          $display headings and the greeting
     * @param ?string          $ui      everything else
     * @param ?string          $mono    the clock, ids and readouts
     * @param list<OsFontFile> $files   font files of the module that the lists name
     */
    public function __construct(
        public ?string $display = null,
        public ?string $ui = null,
        public ?string $mono = null,
        public array $files = [],
    ) {
        foreach ([$display, $ui, $mono] as $list) {
            if ($list !== null && preg_match('/\A(?:\'[\w -]+\'|"[\w -]+"|[\w -]+)(?:\s*,\s*(?:\'[\w -]+\'|"[\w -]+"|[\w -]+))*\z/u', $list) !== 1) {
                throw new \InvalidArgumentException('OsTypefaces: a typeface is a list of font names, such as "\'My Font\', Arial, sans-serif".');
            }
        }
    }
}
