<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Tool\AsApp;

/**
 * The AI providers app: the connections the platform's assistant, and every other caller of a model, works through.
 * Identity + entry only; the body is rendered by `/os/app/providers`.
 */
#[AsApp(
    name: 'Providers',
    title: 'AI providers',
    entry: '/os/app/providers',
    icon: 'plug-zap',
    summary: 'Open AI providers to connect a model provider, check a connection or change its key.',
    useWhen: 'The user asks which AI model or provider is used, or wants to connect one or change its API key. The key is typed in the window, never here.',
    // The platform's keys are its owner's; the gate and the handlers refuse a site's admin, this keeps the icon out of their launcher.
    operatorOnly: true,
)]
final class ProvidersSkill
{
}
