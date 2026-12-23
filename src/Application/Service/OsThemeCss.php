<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Os\Domain\Model\Theme\OsPalette;
use Semitexa\Os\Domain\Model\Theme\OsTheme;
use Semitexa\Ssr\Application\Service\Asset\AssetManager;

/**
 * A theme as the shell's own variables (shell.css), and nothing else: no
 * selector of the shell is written here, so its layout is out of reach. The
 * two blocks weigh what the shell's own do and what a person's skin does; the
 * page puts them between the two.
 */
final class OsThemeCss
{
    /** How far each text tier fades into the page, as in the OS's own palettes. */
    private const array FADE_ON_DARK = ['text2' => .13, 'text3' => .30, 'textMute' => .42, 'textDim' => .56, 'textFaint' => .64];
    private const array FADE_ON_LIGHT = ['text2' => .07, 'text3' => .17, 'textMute' => .29, 'textDim' => .41, 'textFaint' => .51];

    public static function of(OsTheme $theme): string
    {
        $css = '';
        foreach ($theme->type->files as $file) {
            $css .= sprintf(
                "@font-face{font-family:'%s';src:url(\"%s\") format('woff2');font-weight:%s;font-style:%s;font-display:swap}\n",
                $file->family,
                AssetManager::getUrl($file->path, $file->module),
                $file->weight,
                $file->italic ? 'italic' : 'normal',
            );
        }
        $type = array_filter([
            '--font-display' => $theme->type->display,
            '--font-ui' => $theme->type->ui,
            '--os-font' => $theme->type->ui,
            '--font-mono' => $theme->type->mono,
        ], static fn (?string $v): bool => $v !== null);

        return $css
            . self::block(':root', $type + self::colours($theme->dark, false))
            . self::block(':root[data-skin-mode="light"]', self::colours($theme->light, true));
    }

    /** @return array<string, string> */
    private static function colours(OsPalette $p, bool $light): array
    {
        $fade = $light ? self::FADE_ON_LIGHT : self::FADE_ON_DARK;
        $glow = self::rgb($p->glow ?? $p->accent);
        $text3 = $p->text3 ?? self::mix($p->text, $p->page, $fade['text3']);
        $mute = $p->textMute ?? self::mix($p->text, $p->page, $fade['textMute']);

        return array_filter([
            '--accent' => $p->accent,
            '--accent-rgb' => self::rgb($p->accent),
            '--os-on-accent' => self::readableOn($p->accent),
            '--os-glow-rgb' => $glow,
            '--os-bg' => sprintf(
                'radial-gradient(1100px 620px at 18%% 8%%, rgba(%1$s,%2$s), transparent 60%%), '
                . 'radial-gradient(900px 560px at 86%% 4%%, rgba(%1$s,%3$s), transparent 55%%), linear-gradient(160deg, %4$s, %5$s)',
                $glow,
                $light ? '.10' : '.18',
                $light ? '.08' : '.10',
                $p->page,
                $p->pageEnd ?? $p->page,
            ),
            '--os-surface-rgb' => self::rgb($p->surface ?? $p->panel),
            '--os-panel-rgb' => self::rgb($p->panel),
            '--os-line-rgb' => self::rgb($p->line),
            '--os-deep-rgb' => self::rgb($p->deep ?? $p->page),
            '--os-ink-rgb' => self::rgb($p->field ?? $p->page),
            '--os-shadow-rgb' => $p->shadow === null ? null : self::rgb($p->shadow),
            '--os-text' => $p->text,
            '--os-text-2' => $p->text2 ?? self::mix($p->text, $p->page, $fade['text2']),
            '--os-text-3' => $text3,
            '--os-text-mute' => $mute,
            '--os-text-dim' => $p->textDim ?? self::mix($p->text, $p->page, $fade['textDim']),
            '--os-text-faint' => $p->textFaint ?? self::mix($p->text, $p->page, $fade['textFaint']),
            '--os-ok' => $p->ok,
            '--os-warn' => $p->warn,
            '--os-danger' => $p->danger,
            '--os-code' => $p->code ?? $text3,
            '--os-win-bar' => $p->windowBar ?? $p->panel,
            '--os-win-body' => $p->windowBody ?? $p->page,
            '--os-win-line' => $p->windowLine ?? self::mix($p->line, $p->page, .65),
            '--os-win-text' => $p->text,
            '--os-win-icon' => $text3,
            '--os-win-btn' => self::mix($p->line, $p->windowBar ?? $p->panel, .75),
        ], static fn (?string $v): bool => $v !== null);
    }

    /** @param array<string, string> $vars */
    private static function block(string $selector, array $vars): string
    {
        $css = $selector . '{';
        foreach ($vars as $name => $value) {
            $css .= $name . ':' . $value . ';';
        }

        return $css . "}\n";
    }

    /** "#rrggbb" as "r, g, b", for the shell's rgba(). */
    private static function rgb(string $hex): string
    {
        return implode(', ', self::channels($hex));
    }

    /** $from moved towards $to by $part (0 to 1). */
    private static function mix(string $from, string $to, float $part): string
    {
        $b = self::channels($to);
        $hex = '#';
        foreach (self::channels($from) as $i => $channel) {
            $hex .= sprintf('%02x', (int) round($channel + ($b[$i] - $channel) * $part));
        }

        return $hex;
    }

    /** The darker or the lighter ink, whichever stands out more on $hex (WCAG contrast). */
    private static function readableOn(string $hex): string
    {
        $luminance = 0.0;
        foreach (self::channels($hex) as $i => $channel) {
            $c = $channel / 255;
            $luminance += [.2126, .7152, .0722][$i] * ($c <= .04045 ? $c / 12.92 : (($c + .055) / 1.055) ** 2.4);
        }

        // .00518 is the luminance of #101010 itself: judged as pure black, it won where white reads better.
        return ($luminance + .05) ** 2 > 1.05 * (.00518 + .05) ? '#101010' : '#ffffff';
    }

    /** @return array{int, int, int} */
    private static function channels(string $hex): array
    {
        return [(int) hexdec(substr($hex, 1, 2)), (int) hexdec(substr($hex, 3, 2)), (int) hexdec(substr($hex, 5, 2))];
    }
}
