<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Branding;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Tenant\Layer\TenantLayerInterface;
use Semitexa\Core\Tenant\Layer\TenantLayerValueInterface;
use Semitexa\Core\Tenant\TenantContextInterface;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Os\Application\Handler\PayloadHandler\ProductNameUpdateHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\SettingsAppHandler;
use Semitexa\Os\Application\Payload\Request\ProductNameUpdatePayload;
use Semitexa\Os\Application\Service\OsProductName;
use Semitexa\Platform\User\Application\Service\ProductName;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFunction;

/**
 * tk-osbase-product-branding, scenarios 1 and 5: a site names its product in Settings, and the
 * shell's title and the sign-in and sign-up headings say it (the mails take it through
 * ProductNameInterface); with nothing set they read "Semitexa OS" as before.
 */
final class OsProductNameTest extends TestCase
{
    /** @var array<string, array<string, mixed>> site => key => value */
    private array $stored = [];

    #[Test]
    public function a_site_s_own_name_wins_over_the_install_s_and_is_never_another_site_s(): void
    {
        $museum = $this->names('museum', 'Install Default');
        self::assertSame('Install Default', $museum->here(), 'nothing set: the install default');

        self::assertSame('Museum Pass', $museum->setSiteName("  Museum\n Pass "));
        self::assertSame('Museum Pass', $museum->here());
        self::assertSame('Museum Pass', $museum->of('museum'));
        self::assertSame('Install Default', $museum->of('clinic'), 'another site never hears this one\'s name');
        self::assertSame('Install Default', $museum->of(null));

        $clinic = $this->names('clinic', 'Install Default');
        self::assertSame('Install Default', $clinic->here(), 'kept per site');

        self::assertSame('', $museum->setSiteName(' '), 'blank takes it away');
        self::assertSame('Install Default', $museum->here());
        self::assertSame([], $this->stored['museum'] ?? []);
    }

    #[Test]
    public function with_nothing_set_anywhere_there_is_no_name(): void
    {
        self::assertSame('', $this->names('museum', '')->here());
        self::assertSame('', $this->names(null, '')->of(null));
        self::assertSame('', (new OsProductName())->here(), 'built by hand: no store, no default');
    }

    #[Test]
    public function the_shell_and_the_sign_in_pages_say_the_name_or_semitexa_os(): void
    {
        $views = __DIR__ . '/../../../src/Application/View/templates/';
        $lines = [];
        foreach (['shell.html.twig', 'login.html.twig', 'signup.html.twig'] as $template) {
            $source = (string) file_get_contents($views . $template);
            self::assertSame(1, preg_match_all('#<title>.*</title>#', $source, $m), $template);
            $lines[$template . ':title'] = $m[0][0];
            if ($template !== 'shell.html.twig') {
                self::assertSame(1, preg_match_all('#<h1 class="os-login__brand">.*</h1>#', $source, $h), $template);
                $lines[$template . ':h1'] = $h[0][0];
            }
        }
        self::assertCount(5, $lines);

        $render = static function (string $name, array $context) use ($lines): string {
            $twig = new Environment(new ArrayLoader($lines), ['autoescape' => 'html']);
            $twig->addFunction(new TwigFunction('os_product_name', static fn (): string => $name));

            return implode("\n", array_map(static fn (string $t): string => $twig->render($t, $context), array_keys($lines)));
        };

        $none = $render('', []);
        self::assertSame(5, substr_count($none, 'Semitexa OS'), 'nothing configured: as before');

        $named = $render('Museum <Pass>', []);
        self::assertSame(5, substr_count($named, 'Museum &lt;Pass&gt;'), 'the name, escaped');
        self::assertStringNotContainsString('Semitexa OS', $named);

        self::assertSame(4, substr_count($render('Museum Pass', ['brandTitle' => 'Host Brand']), 'Host Brand'), 'a host that brands its sign-in page still wins there');
    }

    #[Test]
    public function the_owner_names_it_in_settings_and_a_name_too_long_is_refused_whole(): void
    {
        $names = $this->names('museum', 'Install Default');
        $handler = new ProductNameUpdateHandler();
        (new \ReflectionProperty(ProductNameUpdateHandler::class, 'names'))->setValue($handler, $names);

        $payload = new ProductNameUpdatePayload();
        $payload->setName(" Museum\tPass ");
        self::assertSame([], $payload->validate());
        $answer = $handler->handle($payload, new ResourceResponse());
        self::assertSame(200, $answer->getStatusCode());
        self::assertSame(['ok' => true, 'name' => 'Museum Pass', 'shown' => 'Museum Pass'], json_decode((string) $answer->getContent(), true));

        $long = new ProductNameUpdatePayload();
        $long->setName(str_repeat('a', ProductName::MAX + 1));
        self::assertArrayHasKey('name', $long->validate(), 'refused, not saved cut');
        $padded = new ProductNameUpdatePayload();
        $padded->setName(str_repeat(' ', 4 * ProductName::MAX) . str_repeat('a', ProductName::MAX + 1));
        self::assertArrayHasKey('name', $padded->validate(), 'leading spaces do not hide an over-long name');
        $blank = new ProductNameUpdatePayload();
        $blank->setName(str_repeat(" \n", 200));
        self::assertSame([], $blank->validate(), 'only spaces is a blank');
        self::assertSame(['ok' => true, 'name' => '', 'shown' => 'Install Default'], json_decode((string) $handler->handle($blank, new ResourceResponse())->getContent(), true));

        // The Settings field shows the site's own name, the install's as the placeholder.
        $settings = new SettingsAppHandler();
        (new \ReflectionProperty(SettingsAppHandler::class, 'productName'))->setValue($settings, $names);
        $names->setSiteName('Museum "Pass"');
        $field = (new \ReflectionMethod(SettingsAppHandler::class, 'productNameField'))->invoke($settings, static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8'));
        self::assertIsString($field);
        self::assertStringContainsString('id="product-name-form"', $field);
        self::assertStringContainsString('value="Museum &quot;Pass&quot;"', $field);
        self::assertStringContainsString('placeholder="Install Default"', $field);
        self::assertStringContainsString('maxlength="' . ProductName::MAX . '"', $field);
    }

    #[Test]
    public function a_request_that_names_no_name_is_refused_and_only_an_explicit_blank_clears(): void
    {
        $names = $this->names('museum', 'Install Default');
        $names->setSiteName('Museum Pass');

        $missing = new ProductNameUpdatePayload();
        self::assertSame(['name' => ['A product name is required; send "" to clear it.']], $missing->validate(), 'a missing field is not a blank');
        self::assertSame('Museum Pass', $names->here(), 'and nothing was cleared');

        $blank = new ProductNameUpdatePayload();
        $blank->setName('');
        self::assertSame([], $blank->validate(), 'an explicit "" is the blank that clears');
        $handler = new ProductNameUpdateHandler();
        (new \ReflectionProperty(ProductNameUpdateHandler::class, 'names'))->setValue($handler, $names);
        self::assertSame(['ok' => true, 'name' => '', 'shown' => 'Install Default'], json_decode((string) $handler->handle($blank, new ResourceResponse())->getContent(), true));
    }

    #[Test]
    public function settings_offers_no_save_when_the_stored_name_cannot_be_read(): void
    {
        $names = $this->names('museum', 'Install Default', readsFail: true);
        self::assertSame('Install Default', $names->here(), 'a heading still never fails over its name');
        try {
            $names->storedSiteName();
            self::fail('a failed read must not pass as "nothing set"');
        } catch (\RuntimeException) {
        }

        $settings = new SettingsAppHandler();
        (new \ReflectionProperty(SettingsAppHandler::class, 'productName'))->setValue($settings, $names);
        $field = (new \ReflectionMethod(SettingsAppHandler::class, 'productNameField'))->invoke($settings, static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8'));
        self::assertIsString($field);
        self::assertMatchesRegularExpression('#<input id="product-name"[^>]* disabled>#', $field, 'the editor is closed');
        self::assertMatchesRegularExpression('#<button id="product-name-save" type="submit" disabled>#', $field, 'no save that would write a blank over the stored name');
        self::assertStringContainsString('class="hint err" id="product-name-hint">The saved name could not be read', $field, 'the failure is said');

        $readable = new SettingsAppHandler();
        (new \ReflectionProperty(SettingsAppHandler::class, 'productName'))->setValue($readable, $this->names('museum', 'Install Default'));
        $open = (new \ReflectionMethod(SettingsAppHandler::class, 'productNameField'))->invoke($readable, static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8'));
        self::assertIsString($open);
        self::assertStringContainsString('<button id="product-name-save" type="submit">Save</button>', $open, 'the field is there');
        self::assertStringNotContainsString('disabled', $open, 'a readable name keeps its editor open');
    }

    private function names(?string $site, string $default, bool $readsFail = false): OsProductName
    {
        $names = new OsProductName();
        $stored = &$this->stored;
        $key = $site ?? '';
        (new \ReflectionProperty(OsProductName::class, 'default'))->setValue($names, $default);
        (new \ReflectionProperty(OsProductName::class, 'settings'))->setValue($names, new class ($stored, $key, $readsFail) implements SettingsStoreInterface {
            /** @param array<string, array<string, mixed>> $stored */
            public function __construct(private array &$stored, private string $site, private bool $readsFail) {}
            public function get(string $moduleKey, string $key): mixed
            {
                if ($this->readsFail) {
                    throw new \RuntimeException('settings store unavailable');
                }

                return $this->stored[$this->site][$moduleKey . '.' . $key] ?? null;
            }
            public function set(string $moduleKey, string $key, mixed $value): void { $this->stored[$this->site][$moduleKey . '.' . $key] = $value; }
            public function remove(string $moduleKey, string $key): void { unset($this->stored[$this->site][$moduleKey . '.' . $key]); }
            public function has(string $moduleKey, string $key): bool { return isset($this->stored[$this->site][$moduleKey . '.' . $key]); }
            public function getForUser(string $moduleKey, string $key, string $userId): mixed { return null; }
            public function setForUser(string $moduleKey, string $key, mixed $value, string $userId): void {}
            public function claim(string $moduleKey, string $key, mixed $expected, mixed $next): bool { return false; }
            /** @return array<string, mixed> */
            public function getAll(string $moduleKey): array { return []; }
            /** @return array<string, mixed> */
            public function getAllForUser(string $moduleKey, string $userId): array { return []; }
            public function removeForUser(string $moduleKey, string $key, string $userId): void {}
            public function hasForUser(string $moduleKey, string $key, string $userId): bool { return false; }
        });
        if ($site !== null) {
            $context = new class ($site) implements TenantContextInterface {
                public function __construct(private string $id) {}
                public function getTenantId(): string { return $this->id; }
                public function getLayer(TenantLayerInterface $layer): ?TenantLayerValueInterface { return null; }
                public function hasLayer(TenantLayerInterface $layer): bool { return false; }
            };
            (new \ReflectionProperty(OsProductName::class, 'tenants'))->setValue($names, new class ($context) implements TenantContextStoreInterface {
                public function __construct(private TenantContextInterface $context) {}
                public function get(): TenantContextInterface { return $this->context; }
                public function tryGet(): TenantContextInterface { return $this->context; }
                public function set(TenantContextInterface $context): void { $this->context = $context; }
                public function clear(): void {}
            });
        }

        return $names;
    }
}
