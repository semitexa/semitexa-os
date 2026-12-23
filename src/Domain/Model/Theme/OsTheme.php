<?php

declare(strict_types=1);

namespace Semitexa\Os\Domain\Model\Theme;

/**
 * An app's colours and typefaces for the shell. Values only: the CSS is the
 * OS's own, so a theme cannot move, hide or resize any part of it. Both
 * palettes are asked for, since every person switches between them.
 */
final readonly class OsTheme
{
    public function __construct(
        public OsPalette $dark,
        public OsPalette $light,
        public OsTypefaces $type = new OsTypefaces(),
    ) {}
}
