<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\View;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Os\Application\Payload\Request\AgentAnswerPayload;
use Semitexa\Os\Application\Resource\Response\OsShellResource;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

/** What a person reads and presses when an application asks to work as them. */
final class AgentRequestDialogTest extends TestCase
{
    private const array ASKED = ['refusal' => '', 'id' => 'r1', 'client' => 'Claude <i>', 'verified' => false, 'goesTo' => 'elsewhere.example', 'account' => 'anna@clinic.test', 'whyNot' => null, 'back' => null];

    #[Test]
    public function an_unknown_application_is_shown_with_its_address_and_a_warning(): void
    {
        $page = self::page(self::ASKED);

        self::assertStringContainsString('Connect “Claude &lt;i&gt;”?', $page, 'the name is the application\'s own word');
        self::assertStringContainsString('<b>elsewhere.example</b>', $page);
        self::assertStringContainsString('<b>anna@clinic.test</b>', $page);
        self::assertStringContainsString('does not know this application', $page);
        self::assertStringContainsString('action="' . AgentAnswerPayload::PATH . '"', $page);
        self::assertStringContainsString('name="_csrf"', $page);
        self::assertStringContainsString('name="asked" value="r1"', $page);
        self::assertSame(['deny', AgentAnswerPayload::ALLOW], self::answers($page));
        self::assertMatchesRegularExpression('/value="deny"[^>]*autofocus/', $page, 'Enter is not a yes');

        $known = self::page(['verified' => true] + self::ASKED);
        self::assertSame(['deny', AgentAnswerPayload::ALLOW], self::answers($known));
        self::assertStringNotContainsString('does not know this application', $known);
    }

    #[Test]
    public function whoever_cannot_say_yes_is_offered_no_such_button(): void
    {
        $page = self::page(['whyNot' => 'Choose your own password first.', 'back' => 'https://elsewhere.example/cb?error=access_denied&state=s'] + self::ASKED);

        self::assertStringContainsString('Choose your own password first.', $page);
        self::assertStringContainsString('<b>elsewhere.example</b>', $page, 'where the link leads');
        self::assertStringContainsString('does not know this application', $page);
        self::assertStringContainsString('<form method="dialog"', $page, 'closed without a word to the server');
        self::assertStringContainsString('href="https://elsewhere.example/cb?error=access_denied&amp;state=s"', $page);
        self::assertSame([], self::answers($page));
    }

    #[Test]
    public function a_refusal_asks_nothing(): void
    {
        $page = self::page(['refusal' => 'This application is not registered on this site.']);

        self::assertStringContainsString('This application is not registered on this site.', $page);
        self::assertStringContainsString('<form method="dialog"', $page);
        self::assertSame([], self::answers($page));
    }

    /** @param array<string, mixed> $asked */
    private static function page(array $asked): string
    {
        $twig = new Environment(new FilesystemLoader(__DIR__ . '/../../../src/Application/View/templates'), ['strict_variables' => true, 'cache' => false]);
        $twig->addFunction(new TwigFunction('csrf_field', static fn (): string => '<input type="hidden" name="_csrf" value="t">', ['is_safe' => ['html']]));

        return $twig->render('agent-request.html.twig', ['asked' => new OsShellResource()->withAgentRequest($asked)->getRenderContext()['agentRequest']]);
    }

    /** @return list<string> */
    private static function answers(string $page): array
    {
        preg_match_all('/name="answer" value="([^"]*)"/', $page, $found);

        return $found[1];
    }
}
