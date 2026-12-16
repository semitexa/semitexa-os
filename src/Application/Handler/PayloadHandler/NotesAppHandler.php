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
        // JSON_HEX_TAG: a note holding "</script>" must not end the data block.
        $data = (string) json_encode(
            ['text' => $this->notes->read() ?? '', 'adoptDeviceNote' => $this->notes->mayAdoptDeviceNote()],
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE,
        );
        $html = <<<'HTML'
<!DOCTYPE html>
<html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Notes</title>
<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans:wght@400;500;600&family=IBM+Plex+Mono:wght@400&display=swap" rel="stylesheet">
<style>
  *{box-sizing:border-box} html,body{margin:0;height:100%}
  body{font-family:'IBM Plex Sans',system-ui,sans-serif;background:var(--bg);color:var(--text);display:flex;flex-direction:column}
  .bar{display:flex;align-items:center;gap:10px;padding:10px 14px;border-bottom:1px solid rgba(var(--line-rgb),.18);font-size:12px;color:var(--mute)}
  .bar b{color:var(--strong);font-weight:600}
  .saved{margin-left:auto;font-family:'IBM Plex Mono',monospace;font-size:11px;color:var(--ok);opacity:0;transition:opacity .3s}
  .saved.show{opacity:1}
  textarea{flex:1;width:100%;border:none;outline:none;resize:none;background:transparent;color:var(--strong);
    font-family:'IBM Plex Sans',sans-serif;font-size:15px;line-height:1.7;padding:16px 18px}
  textarea::placeholder{color:var(--dim)}
  :root{color-scheme:dark;--bg:#1e1e2e;--text:#dbe7ff;--strong:#eaf2ff;--mute:#8d9bb8;--dim:#5d6b86;--line-rgb:148,163,184;--ok:#5eead4}
  :root[data-mode=light]{color-scheme:light;--bg:#f6f8fc;--text:#243447;--strong:#16222e;--mute:#55677e;--dim:#8593a8;--line-rgb:100,116,139;--ok:#0e8a72}
</style><script src="__THEME_SYNC_JS__"></script>
</head>
<body>
  <div class="bar">📝 <b>Notes</b> · yours only <span class="saved" id="saved">saved</span></div>
  <textarea id="n" placeholder="Write something…"></textarea>
<script type="application/json" id="notes-data">__NOTES_DATA__</script>
<script src="__NOTES_APP_JS__"></script>
</body></html>
HTML;

        return $resource
            ->setContent(CspNonce::stamp(strtr($html, [
                '__THEME_SYNC_JS__' => AssetManager::getUrl('js/app-theme-sync.js', 'os'),
                '__NOTES_APP_JS__' => AssetManager::getUrl('js/notes-app.js', 'os'),
                '__NOTES_DATA__' => $data,
            ])))
            ->setHeader('Content-Type', 'text/html; charset=utf-8')
            // The page carries the person's note: no cache keeps a copy.
            ->setHeader('Cache-Control', 'no-store');
    }
}
