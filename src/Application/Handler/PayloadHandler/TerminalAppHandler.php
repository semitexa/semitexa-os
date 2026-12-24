<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\CspNonce;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Assistant\Application\Service\TenantSkillScope;
use Semitexa\Os\Application\Payload\Request\TerminalAppPayload;
use Semitexa\Assistant\Domain\Model\SkillManifest;
use Semitexa\Os\Application\Service\OsAppHead;
use Semitexa\Os\Application\Service\OsSkillText;
use Semitexa\Os\Application\Service\OsSkillScope;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Ssr\Application\Service\Asset\AssetManager;

/**
 * Renders the Terminal dialog body — a console-skill terminal. Lists the
 * `console`-channel skills (the ones kept out of the main intent-first UI) and
 * runs them via POST /os/terminal/run (TerminalRunHandler), printing the
 * output into a log. Standalone HTML (the Focus zone embeds it as an iframe).
 */
#[AsPayloadHandler(payload: TerminalAppPayload::class, resource: ResourceResponse::class)]
final class TerminalAppHandler implements TypedHandlerInterface
{
    #[InjectAsMutable]
    protected SessionInterface $session;

    #[InjectAsReadonly]
    protected OsSkillScope $skillScope;

    #[InjectAsReadonly]
    protected TenantSkillScope $skills;

    public function handle(TerminalAppPayload $payload, ResourceResponse $resource): ResourceResponse
    {
        $scope = $this->skillScope->forSession(isset($this->session) ? $this->session : null);
        $manifest = $scope === null
            ? SkillManifest::emptyFor(['console'])
            : $this->skills->manifestFor($scope, ['console']);
        $console = [];
        foreach ($manifest->skills() as $skill) {
            // The manifest is already scoped to 'console'; isUi() still matters
            // because a skill may declare both and a UI skill has no command to
            // type at a terminal.
            if (!$skill->isUi()) {
                $console[] = [
                    'name' => $skill->name,
                    'summary' => OsSkillText::summary($skill),
                    'risk' => $skill->riskLevel->value,
                ];
            }
        }
        // JSON_HEX_TAG: it sits in a data block, where "</script>" in a summary
        // would end the block.
        $skillsJson = (string) json_encode($console, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);

        $words = OsWords::ofConsole();
        $html = <<<'HTML'
<!DOCTYPE html>
<html lang="__LANG__"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>__TITLE__</title>
__APP_HEAD__
<style>
  body.os-app{height:100vh;padding:0;display:flex;flex-direction:column;font:14px/1.55 var(--font-mono)}
  .hint{display:flex;flex-wrap:wrap;gap:8px;align-items:center;padding:12px 20px;border-bottom:1px solid var(--os-hairline);color:var(--os-text-mute);font-family:var(--font-ui)}
  .hint b{color:var(--os-text-3);font-weight:500}
  #chips{display:flex;flex-wrap:wrap;gap:8px}
  .chip{cursor:pointer;color:var(--accent);border:1px solid rgba(var(--accent-rgb),.35);border-radius:8px;padding:3px 10px}
  .chip:hover{background:rgba(var(--accent-rgb),.12)}
  .out{flex:1;overflow:auto;padding:18px 20px;white-space:pre-wrap}
  .cmd{color:var(--os-ok)} .err{color:var(--os-danger)} .muted{color:var(--os-text-mute)}
  .row{display:flex;align-items:center;gap:10px;padding:6px 20px;border-top:1px solid var(--os-hairline);background:var(--os-card)}
  .row span{color:var(--accent)}
  body.os-app .row input{flex:1;padding:0;border:none;background:transparent;font-family:var(--font-mono)}
  body.os-app .row input:focus-visible{box-shadow:none}
</style>
</head>
<body class="os-app">
  <div class="hint"><b>{{skills}}</b> <span id="chips"></span></div>
  <div class="out" id="out"><span class="muted">{{how}}</span></div>
  <div class="row"><span>&gt;</span><input id="cmd" placeholder="{{placeholder}}" autocomplete="off" autofocus></div>
<script type="application/json" id="terminal-skills">%SKILLS%</script>
__SCRIPT_WORDS__
<script src="__TERMINAL_APP_JS__"></script>
</body></html>
HTML;

        return $resource
            ->setContent(CspNonce::stamp($words->fill($html, 'os.terminal.', [
                '__LANG__' => $words->lang(),
                '__TITLE__' => $words->html('os.skills.terminal.title'),
                '%SKILLS%' => $skillsJson,
                '__APP_HEAD__' => OsAppHead::html(),
                '__SCRIPT_WORDS__' => OsAppHead::words($words, 'os.terminal.script.'),
                '__TERMINAL_APP_JS__' => AssetManager::getUrl('js/terminal-app.js', 'os'),
            ])))
            ->setHeader('Content-Type', 'text/html; charset=utf-8');
    }
}
