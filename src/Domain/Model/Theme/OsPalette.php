<?php

declare(strict_types=1);

namespace Semitexa\Os\Domain\Model\Theme;

/**
 * The colours of one mode, each #rrggbb. Five say everything; the rest are
 * derived from them unless given. The status colours and the shadow are the
 * OS's own unless given.
 */
final readonly class OsPalette
{
    /**
     * @param string  $accent       what is active or asks for a click
     * @param string  $page         the desktop
     * @param string  $panel        cards and raised surfaces
     * @param string  $line         borders and hairlines
     * @param string  $text         main text
     * @param ?string $pageEnd      where the desktop's gradient ends; $page: a plain one
     * @param ?string $glow         the light in the desktop's corners; $accent
     * @param ?string $surface      menus and the search bar; $panel
     * @param ?string $deep         the deepest surfaces; $page
     * @param ?string $field        inside of inputs; $page
     * @param ?string $text2        bright secondary text; this and the next four fade from $text to $page
     * @param ?string $windowBar    a window's title bar; $panel
     * @param ?string $windowBody   a window before its page has loaded; $page
     * @param ?string $windowLine   a window's border; $line mixed into $page
     * @param ?string $shadow       the colour of shadows
     */
    public function __construct(
        public string $accent,
        public string $page,
        public string $panel,
        public string $line,
        public string $text,
        public ?string $pageEnd = null,
        public ?string $glow = null,
        public ?string $surface = null,
        public ?string $deep = null,
        public ?string $field = null,
        public ?string $text2 = null,
        public ?string $text3 = null,
        public ?string $textMute = null,
        public ?string $textDim = null,
        public ?string $textFaint = null,
        public ?string $windowBar = null,
        public ?string $windowBody = null,
        public ?string $windowLine = null,
        public ?string $ok = null,
        public ?string $warn = null,
        public ?string $danger = null,
        public ?string $code = null,
        public ?string $shadow = null,
    ) {
        foreach (get_object_vars($this) as $name => $colour) {
            if (is_string($colour) && preg_match('/\A#[0-9a-fA-F]{6}\z/', $colour) !== 1) {
                throw new \InvalidArgumentException(sprintf('OsPalette: %s is a colour written #rrggbb.', $name));
            }
        }
    }
}
