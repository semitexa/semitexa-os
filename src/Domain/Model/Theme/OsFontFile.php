<?php

declare(strict_types=1);

namespace Semitexa\Os\Domain\Model\Theme;

/** A .woff2 file among a module's static assets. */
final readonly class OsFontFile
{
    /**
     * @param string $family the name the typeface lists use
     * @param string $module the module that serves it, as in asset()
     * @param string $path   the file in its Static directory, as in asset()
     * @param string $weight one weight ('400') or a variable font's range ('400 800')
     */
    public function __construct(
        public string $family,
        public string $module,
        public string $path,
        public string $weight = '400',
        public bool $italic = false,
    ) {
        if (preg_match('/\A[\w -]+\z/u', $family) !== 1) {
            throw new \InvalidArgumentException('OsFontFile: the family is a plain font name.');
        }
        if (preg_match('#\A[\w-]+\z#', $module) !== 1 || preg_match('#\A[\w-]+(?:[/.][\w-]+)*\.woff2\z#', $path) !== 1) {
            throw new \InvalidArgumentException('OsFontFile: a .woff2 file of a module, such as fonts/display.woff2.');
        }
        if (preg_match('/\A[1-9]\d{0,2}(?: [1-9]\d{0,2})?\z/', $weight) !== 1) {
            throw new \InvalidArgumentException('OsFontFile: the weight is a number or two, such as 400 or "400 800".');
        }
    }
}
