<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Log\LoggerInterface;
use Semitexa\Os\Application\Payload\Request\PromptsSavePayload;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Prompt\Application\Service\PromptOverrideStore;

/**
 * Persists a prompt override for the current tenant (save/reset/restore) from the
 * Prompts editor, returning JSON. Tenant is resolved from request context by the
 * store, so the editor is per-tenant automatically.
 */
#[AsPayloadHandler(payload: PromptsSavePayload::class, resource: ResourceResponse::class)]
final class PromptsSaveHandler implements TypedHandlerInterface
{
    #[InjectAsReadonly]
    protected PromptOverrideStore $overrides;

    #[InjectAsReadonly]
    protected LoggerInterface $logger;

    public function handle(PromptsSavePayload $payload, ResourceResponse $resource): ResourceResponse
    {
        $words = OsWords::ofConsole();
        $id = trim($payload->getId());
        if ($id === '') {
            return $this->json($resource, ['ok' => false, 'error' => $words->say('os.prompts.refused.no-prompt')], 422);
        }

        $action = $payload->getAction();

        try {
            if ($action === 'reset') {
                $this->overrides->remove($id);

                return $this->json($resource, ['ok' => true, 'id' => $id, 'overridden' => false], 200);
            }

            if ($action === 'restore') {
                $version = $payload->getVersion();
                if (!ctype_digit($version) || !$this->overrides->revert($id, (int) $version)) {
                    return $this->json($resource, ['ok' => false, 'error' => $words->say('os.prompts.refused.no-such-version')], 404);
                }

                // Hand back the text now in effect: the version log is best-effort,
                // so the newest history entry may still be the previous save.
                return $this->json($resource, [
                    'ok' => true,
                    'id' => $id,
                    'overridden' => true,
                    'restored' => (int) $version,
                    'system' => $this->overrides->override($id),
                ], 200);
            }

            // Explicit allowlist: only an explicit "save" persists an override.
            // Payload validation already enforces this, but the handler must not
            // fall through to a write for an unexpected action if that is bypassed.
            if ($action !== 'save') {
                return $this->json($resource, ['ok' => false, 'error' => $words->say('os.prompts.refused.action', ['actions' => implode(', ', PromptsSavePayload::ACTIONS)])], 422);
            }

            $system = $payload->getSystem();
            if (trim($system) === '') {
                return $this->json($resource, ['ok' => false, 'error' => $words->say('os.prompts.refused.empty')], 422);
            }

            $this->overrides->set($id, $system);

            return $this->json($resource, ['ok' => true, 'id' => $id, 'overridden' => true], 200);
        } catch (\Throwable $e) {
            // Log server-side; never return the raw exception message to the client.
            $this->logger->error('PromptsSaveHandler: could not save override', ['prompt' => $id, 'error' => $e->getMessage()]);

            return $this->json($resource, ['ok' => false, 'error' => $words->say('os.prompts.refused.not-saved')], 500);
        }
    }

    /**
     * @param array<string, mixed> $body
     */
    private function json(ResourceResponse $resource, array $body, int $status): ResourceResponse
    {
        return $resource
            ->setStatusCode($status)
            ->setContent((string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
            ->setHeader('Content-Type', 'application/json; charset=utf-8');
    }
}
