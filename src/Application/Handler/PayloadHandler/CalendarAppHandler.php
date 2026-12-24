<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\CspNonce;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Os\Application\Payload\Request\CalendarAppPayload;
use Semitexa\Os\Application\Service\OsAppHead;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Ssr\Application\Service\Asset\AssetManager;

/**
 * Renders the Calendar dialog body — hosts the real `platform.calendar`
 * component (the OS dogfoods the platform component) by mounting its shell +
 * loading the platform-ui calendar assets, tinted to the OS dark palette via
 * `--ui-*` overrides. Standalone HTML embedded as an iframe by the Focus zone.
 * Its words are the component's own (platform-ui's packs), in the console's
 * language; the names of days and months are the browser's, for the page's `lang`.
 */
#[AsPayloadHandler(payload: CalendarAppPayload::class, resource: ResourceResponse::class)]
final class CalendarAppHandler implements TypedHandlerInterface
{
    public function handle(CalendarAppPayload $payload, ResourceResponse $resource): ResourceResponse
    {
        $html = <<<'HTML'
<!DOCTYPE html>
<html lang="__LANG__"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>__TITLE__</title>
__APP_HEAD__
<link rel="stylesheet" href="__CALENDAR_CSS__">
<style>
  body{box-sizing:border-box;height:100vh;margin:0;padding:20px 24px 24px;background:var(--os-win-body);font-family:var(--font-ui)}
  .uical{height:100%}
</style>
</head>
<body>
  <div
    data-ui-calendar="1"
    data-ui-calendar-endpoint="/platform/calendar/events"
    data-ui-calendar-save="/platform/calendar/events/save"
    data-ui-calendar-delete="/platform/calendar/events/delete"
    data-ui-calendar-view="month"
    data-ui-calendar-live="0"
    data-ui-calendar-words="__CALENDAR_WORDS__"
    class="uical"></div>
  <script type="importmap">__IMPORT_MAP__</script>
  <script type="module" src="__CALENDAR_RUNTIME_JS__"></script>
</body></html>
HTML;

        // Fingerprinted URLs so StaticAssetHandler can serve the platform-ui
        // assets with immutable caching (raw /assets/ URLs forfeit that).
        // calendar-runtime is an ES module importing 'platform-ui/core' and
        // 'platform-ui/dates' — the import map (which must precede the module
        // tag) resolves those to fingerprinted URLs; the import graph loads
        // them, so only the runtime needs a script tag.
        $importMap = json_encode([
            'imports' => [
                'platform-ui/core' => AssetManager::getUrl('js/ui-core.js', 'platform-ui'),
                'platform-ui/dates' => AssetManager::getUrl('js/calendar-dates.js', 'platform-ui'),
            ],
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $words = OsWords::ofConsole();
        $html = strtr($html, [
            '__LANG__' => $words->lang(),
            '__TITLE__' => $words->html('os.skills.calendar.title'),
            '__CALENDAR_WORDS__' => OsWords::escaped(json_encode((object) $words->under('platform-ui.calendar.'), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
            '__APP_HEAD__' => OsAppHead::html(),
            '__CALENDAR_CSS__' => AssetManager::getUrl('css/calendar.css', 'platform-ui'),
            '__IMPORT_MAP__' => $importMap,
            '__CALENDAR_RUNTIME_JS__' => AssetManager::getUrl('js/calendar-runtime.js', 'platform-ui'),
        ]);

        return $resource
            ->setContent(CspNonce::stamp($html))
            ->setHeader('Content-Type', 'text/html; charset=utf-8');
    }
}
