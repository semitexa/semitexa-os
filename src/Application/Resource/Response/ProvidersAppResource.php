<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Resource\Response;

use Semitexa\Core\Attribute\AsResource;
use Semitexa\Core\Contract\ResourceInterface;
use Semitexa\Llm\Domain\Model\LlmProviderType;
use Semitexa\Os\Application\Service\ModelConnectionsView;
use Semitexa\Os\Application\Service\OsAppHead;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Ssr\Application\Service\Http\Response\HtmlResponse;

/**
 * The AI providers window: its texts are the os.providers.* of the language packs, and its script draws the rest from
 * a block of JSON that holds no key.
 *
 * @phpstan-import-type Shown from ModelConnectionsView
 * @phpstan-import-type OfSettings from ModelConnectionsView
 */
#[AsResource(handle: 'os-providers-app', template: '@project-layouts-Os/providers-app.html.twig')]
final class ProvidersAppResource extends HtmlResponse implements ResourceInterface
{
    /**
     * @param list<Shown>|null $connections null = they are not this person's to see
     * @param list<OfSettings> $settings
     * @param list<LlmProviderType> $types
     * @param list<array{route: string, title: string, setting: string, decided: bool}> $tasks that can have a model of their own
     */
    public function asWindow(OsWords $words, ?array $connections, array $settings, array $types, array $tasks): static
    {
        // JSON_HEX_TAG: "</script>" in a name must not end the block.
        $data = json_encode(['connections' => $connections ?? [], 'settings' => $settings, 'types' => $types, 'tasks' => $tasks], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_THROW_ON_ERROR);

        return $this->with('title', $words->say('os.skills.providers.title'))
            ->with('words', $words->under('os.providers.'))
            ->with('refused', $connections === null)
            ->with('scriptWords', OsAppHead::words($words, 'os.providers.script.'))
            ->with('data', $data);
    }
}
