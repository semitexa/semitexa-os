<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\CspNonce;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Os\Application\Payload\Request\PromptsAppPayload;
use Semitexa\Os\Application\Service\OsAppHead;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Prompt\Application\Service\PromptOverrideStore;
use Semitexa\Prompt\Application\Service\PromptRegistry;
use Semitexa\Prompt\Domain\Model\PromptTemplate;
use Semitexa\Ssr\Application\Service\Asset\AssetManager;

/**
 * Renders the Prompts editor dialog body — a self-contained, interactive editor
 * that lists the prompt catalog and lets the operator override any prompt's
 * system text for the current tenant (saved to the semitexa-prompt DB override
 * layer). Standalone HTML because the Focus zone embeds it as an iframe.
 */
#[AsPayloadHandler(payload: PromptsAppPayload::class, resource: ResourceResponse::class)]
final class PromptsAppHandler implements TypedHandlerInterface
{
    #[InjectAsReadonly]
    protected PromptOverrideStore $overrides;

    public function handle(PromptsAppPayload $payload, ResourceResponse $resource): ResourceResponse
    {
        $words = OsWords::ofConsole();
        $data = json_encode(
            ['prompts' => $this->catalogView($words)],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT,
        );

        // One pass: prompt text is user data and must not be scanned for the
        // second placeholder after the first is filled in.
        $html = $words->fill($this->page(), 'os.prompts.', [
            '__LANG__' => $words->lang(),
            '__TITLE__' => $words->html('os.skills.prompts.title'),
            '__APP_HEAD__' => OsAppHead::html(),
            '__PROMPTS_DATA__' => (string) $data,
            '__SCRIPT_WORDS__' => OsAppHead::words($words, 'os.prompts.script.'),
            '__PROMPTS_APP_JS__' => AssetManager::getUrl('js/prompts-app.js', 'os'),
        ]);

        return $resource
            ->setContent(CspNonce::stamp($html))
            ->setHeader('Content-Type', 'text/html; charset=utf-8');
    }

    /**
     * The catalog overlaid with the current tenant's overrides.
     *
     * @return list<array{id: string, channel: string, description: string, variables: list<string>, base: string|null, override: string|null}>
     */
    private function catalogView(OsWords $words): array
    {
        $catalog = (new PromptRegistry())->all();
        $overrides = $this->safeOverrides();

        $rows = [];
        $seen = [];
        foreach ($catalog as $template) {
            $seen[$template->id] = true;
            $rows[] = $this->row($template, $overrides[$template->id] ?? null);
        }

        // Overrides for prompts no longer in the catalog: keep them visible so
        // they can be inspected / reset rather than silently orphaned.
        foreach ($overrides as $id => $system) {
            if (!isset($seen[$id])) {
                $rows[] = [
                    'id' => $id,
                    'channel' => $words->say('os.prompts.orphan'),
                    'description' => $words->say('os.prompts.orphan-note'),
                    'variables' => [],
                    'base' => null,
                    'override' => $system,
                ];
            }
        }

        usort($rows, static fn(array $a, array $b): int => strcmp($a['id'], $b['id']));

        return $rows;
    }

    /**
     * @return array{id: string, channel: string, description: string, variables: list<string>, base: string|null, override: string|null}
     */
    private function row(PromptTemplate $template, ?string $override): array
    {
        return [
            'id' => $template->id,
            'channel' => $template->channel,
            'description' => $template->description,
            'variables' => $template->variableNames(),
            'base' => $template->system,
            'override' => $override,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function safeOverrides(): array
    {
        try {
            return $this->overrides->all();
        } catch (\Throwable) {
            // The editor must still open (to catalog) even if the DB is down.
            return [];
        }
    }

    private function page(): string
    {
        return <<<'HTML'
<!DOCTYPE html>
<html lang="__LANG__"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>__TITLE__</title>
__APP_HEAD__
<style>
  body.os-app{height:100vh;padding:0;display:flex;overflow:hidden}
  .side{width:300px;min-width:240px;border-right:1px solid var(--os-hairline);display:flex;flex-direction:column;background:var(--os-card)}
  .side h1{padding:20px 20px 12px;font-size:18px}
  .side .search{margin:0 16px 12px}
  .list{flex:1;overflow-y:auto;padding:0 10px 16px}
  .item{display:flex;align-items:center;gap:8px;padding:11px 12px;border-radius:10px;cursor:pointer}
  .item:hover{background:rgba(var(--os-line-rgb),.12)}
  .item.sel{background:rgba(var(--accent-rgb),.16);color:var(--os-text)}
  .item .id{font-family:var(--font-mono);font-size:13px;flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
  .item .ch{font-size:12px;color:var(--os-text-mute)}
  .dot{width:7px;height:7px;border-radius:50%;background:var(--os-warn);flex:0 0 auto;visibility:hidden}
  .item.ov .dot{visibility:visible}
  .main{flex:1;display:flex;flex-direction:column;min-width:0}
  .head{padding:20px 24px 16px;border-bottom:1px solid var(--os-hairline)}
  .head .pid{font-family:var(--font-mono);font-size:16px;color:var(--os-text);font-weight:500}
  .head .desc{font-size:14px;color:var(--os-text-mute);margin-top:6px}
  .meta{display:flex;flex-wrap:wrap;gap:6px;margin-top:12px}
  .chip{font-family:var(--font-mono);font-size:12px;padding:3px 8px;border-radius:6px;background:rgba(var(--os-line-rgb),.14);color:var(--os-text-3)}
  .chip.v{color:var(--accent);background:rgba(var(--accent-rgb),.12)}
  .badge{font-size:12px;padding:3px 10px;border-radius:20px;font-weight:600}
  .badge.ov{background:color-mix(in srgb,var(--os-warn) 16%,transparent);color:var(--os-warn)}
  .badge.base{background:rgba(var(--os-line-rgb),.14);color:var(--os-text-3)}
  .edit{flex:1;display:flex;flex-direction:column;padding:18px 24px;min-height:0;overflow:auto}
  .lbl{font-size:14px;color:var(--os-text-3);margin-bottom:8px;display:flex;align-items:center;gap:8px}
  body.os-app textarea{flex:1;width:100%;min-height:220px;resize:none;font:14px/1.7 var(--font-mono);padding:14px 16px;tab-size:2}
  .foot{display:flex;flex-wrap:wrap;align-items:center;gap:10px;padding:14px 24px;border-top:1px solid var(--os-hairline)}
  body.os-app .foot button{white-space:nowrap}
  body.os-app button.ghost{background:transparent;border-color:rgba(var(--os-line-rgb),.4);color:var(--os-text-2)}
  .status{margin-left:auto;font-size:13px;color:var(--os-ok);opacity:0;transition:opacity .3s}
  .status.show{opacity:1}
  .status.err{color:var(--os-warn)}
  body.os-app .main>.empty{margin:auto;text-align:center;font-size:15px}
  details{margin-top:14px}
  summary{cursor:pointer;font-size:14px;color:var(--os-text-mute);user-select:none}
  pre.base{margin:8px 0 0;padding:14px 16px;border-radius:10px;background:rgba(var(--os-line-rgb),.10);color:var(--os-text-3);font:13px/1.6 var(--font-mono);white-space:pre-wrap;max-height:200px;overflow:auto}
  .histlist{margin-top:8px;display:flex;flex-direction:column;gap:6px}
  .histrow{display:flex;align-items:center;gap:10px;padding:8px 12px;border-radius:10px;background:rgba(var(--os-line-rgb),.08);font-size:13px}
  .histrow .hv{font-family:var(--font-mono);color:var(--accent);min-width:34px;font-weight:500}
  .histrow .ht{color:var(--os-text-mute);font-size:12px;white-space:nowrap}
  .histrow .hs{flex:1;color:var(--os-text-mute);overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-family:var(--font-mono)}
  .histrow button{min-height:30px;padding:0 12px;font-size:13px}
  .histmute{color:var(--os-text-mute);font-size:13px;padding:4px 2px}
  @media (max-width:640px){body.os-app{flex-direction:column;height:auto;min-height:100vh;overflow:auto}.side{width:auto;max-height:45vh;border-right:0;border-bottom:1px solid var(--os-hairline)}}
</style></head>
<body class="os-app">
  <aside class="side">
    <h1>{{catalog}}</h1>
    <input class="search" id="search" placeholder="{{search}}" autocomplete="off">
    <div class="list" id="list"></div>
  </aside>
  <main class="main" id="main">
    <div class="empty" id="empty">{{select}}</div>
  </main>
  <script type="application/json" id="prompts-data">__PROMPTS_DATA__</script>
  __SCRIPT_WORDS__
  <script src="__PROMPTS_APP_JS__"></script>
</body></html>
HTML;
    }
}
