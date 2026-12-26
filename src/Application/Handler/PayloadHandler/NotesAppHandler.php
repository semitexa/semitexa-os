<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\CspNonce;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Os\Application\Payload\Request\NotesAppPayload;
use Semitexa\Os\Application\Service\NotesStore;
use Semitexa\Os\Application\Service\OsAppHead;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Ssr\Application\Service\Asset\AssetManager;

/**
 * Renders the Notes dialog body — a self-contained, interactive notes editor
 * hosted inside the Notes dialog surface. Standalone HTML because the Focus
 * zone embeds it as an iframe. The note is the signed-in person's own
 * ({@see NotesStore}), handed to the page in a JSON block and saved back
 * through POST /os/notes.
 */
#[AsPayloadHandler(payload: NotesAppPayload::class, resource: ResourceResponse::class)]
final class NotesAppHandler implements TypedHandlerInterface
{
    #[InjectAsReadonly]
    protected NotesStore $notes;

    public function handle(NotesAppPayload $payload, ResourceResponse $resource): ResourceResponse
    {
        $note = $this->notes->read();
        // JSON_HEX_TAG: a note holding "</script>" must not end the data block.
        $data = (string) json_encode(
            ['text' => $note ?? '', 'version' => NotesStore::version($note), 'account' => $this->notes->mark(), 'adoptDeviceNote' => $this->notes->mayAdoptDeviceNote()],
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE,
        );
        $words = OsWords::ofConsole();
        $html = <<<'HTML'
<!DOCTYPE html>
<html lang="__LANG__"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>__TITLE__</title>
__APP_HEAD__
<style>
  body.os-app{height:100vh;padding:0;display:flex;flex-direction:column}
  .bar{display:flex;align-items:center;gap:8px;min-height:44px;padding:0 24px;border-bottom:1px solid var(--os-hairline);font-size:14px;color:var(--os-text-mute)}
  .saved{margin-left:auto;font-size:13px;color:var(--os-ok);opacity:0;transition:opacity .3s}
  .saved.show{opacity:1}
  .saved.bad{color:var(--os-danger)}
  body.os-app textarea{flex:1;width:100%;border:none;border-radius:0;resize:none;background:var(--os-field);font-size:17px;line-height:1.7;padding:22px 24px}
  body.os-app textarea:focus-visible{box-shadow:none}
</style>
</head>
<body class="os-app">
  <div class="bar">{{only-you}} <span class="saved" id="saved"></span></div>
  <textarea id="n" placeholder="{{placeholder}}"></textarea>
<script type="application/json" id="notes-data">__NOTES_DATA__</script>
__SCRIPT_WORDS__
<script src="__NOTES_APP_JS__"></script>
<script src="__UNSAVED_JS__"></script>
</body></html>
HTML;

        return $resource
            ->setContent(CspNonce::stamp($words->fill($html, 'os.notes.', [
                '__LANG__' => $words->lang(),
                '__TITLE__' => $words->html('os.skills.notes.title'),
                '__APP_HEAD__' => OsAppHead::html(),
                '__SCRIPT_WORDS__' => OsAppHead::words($words, 'os.notes.script.'),
                '__NOTES_APP_JS__' => AssetManager::getUrl('js/notes-app.js', 'os'),
                '__UNSAVED_JS__' => AssetManager::getUrl('js/app-window-unsaved.js', 'os'),
                '__NOTES_DATA__' => $data,
            ])))
            ->setHeader('Content-Type', 'text/html; charset=utf-8')
            // The page carries the person's note: no cache keeps a copy.
            ->setHeader('Cache-Control', 'no-store');
    }
}
