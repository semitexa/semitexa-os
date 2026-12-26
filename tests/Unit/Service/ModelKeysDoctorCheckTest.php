<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Os\Application\Service\ModelConnections;
use Semitexa\Os\Application\Service\ModelKeys;
use Semitexa\Os\Application\Service\ModelKeysDoctorCheck;
use Semitexa\Os\Domain\Model\ModelConnection;
use Semitexa\Os\Tests\Fixtures\HasModelConnections;

/** `system:doctor` says when a stored key of a model provider does not open any more, before a chat does. */
final class ModelKeysDoctorCheckTest extends TestCase
{
    use HasModelConnections;

    protected function setUp(): void
    {
        $this->set('APP_SECRET', 'made-up-secret-of-a-test-one');
        $this->set('APP_SECRET_PREVIOUS', '');
        $this->emptyDatabase();
        $this->worker();
    }

    protected function tearDown(): void
    {
        $this->orm->shutdown();
        $this->restoreEnvironment();
    }

    #[Test]
    public function it_names_the_connections_whose_keys_do_not_open(): void
    {
        self::assertSame(['skip', 'No connection to a model provider is stored: the models of the .env are used, if any are set.'], $this->said());

        $this->store('01a2b000-0000-7000-8000-000000000001', 'Main', 'made-up-key-of-a-test');
        $this->store('01a2b000-0000-7000-8000-000000000002', 'At home', '');
        self::assertSame(['pass', '2 stored, and every key opens with APP_SECRET alone.'], $this->said());

        $this->set('APP_SECRET', 'made-up-secret-of-a-test-two');
        $this->store('01a2b000-0000-7000-8000-000000000003', 'New', 'made-up-key-of-a-test');
        self::assertSame(['fail', 'APP_SECRET is not the one these keys were stored with: "Main". Their providers cannot be asked.'], $this->said());

        // Each opens again, but one of them with the former secret alone: it may be forgotten once that key was used.
        $this->set('APP_SECRET_PREVIOUS', 'made-up-secret-of-a-test-one');
        self::assertSame(['warn', 'These keys open only with the former secret still, so it has to stay in APP_SECRET_PREVIOUS: "Main".'], $this->said());
        $this->source->connections();
        self::assertSame(['pass', '3 stored, and every key opens with APP_SECRET alone.'], $this->said());
    }

    /** A site is served by its own connection alone, not by the .env either: its key is as much a question. */
    #[Test]
    public function the_keys_of_the_sites_are_looked_at_too(): void
    {
        $this->store('01a2b000-0000-7000-8000-000000000001', 'Main', 'made-up-key-of-a-test', 'site-a');
        self::assertSame(['pass', '1 stored, and every key opens with APP_SECRET alone.'], $this->said());

        $this->set('APP_SECRET', 'made-up-secret-of-a-test-two');
        self::assertSame(['fail', 'APP_SECRET is not the one these keys were stored with: "Main" of the site site-a. Their providers cannot be asked.'], $this->said());

        $this->set('APP_SECRET_PREVIOUS', 'made-up-secret-of-a-test-one');
        self::assertSame(['warn', 'These keys open only with the former secret still, so it has to stay in APP_SECRET_PREVIOUS: "Main" of the site site-a.'], $this->said());
    }

    /** The console builds a check itself, without the container. */
    #[Test]
    public function it_finds_the_database_by_itself(): void
    {
        $this->set('DB_DRIVER', 'sqlite');
        $this->set('DB_SQLITE_PATH', '');
        $this->set('DB_SQLITE_MEMORY', '1');

        self::assertSame('No connection to a model provider is stored: the models of the .env are used, if any are set.', (new ModelKeysDoctorCheck())->run()->message);
    }

    #[Test]
    public function a_database_that_does_not_answer_is_a_warning(): void
    {
        $this->orm->getAdapter()->execute('DROP TABLE os_model_connection');
        $this->orm->getAdapter()->execute('CREATE TABLE os_model_connection (id TEXT)');

        $said = $this->said();
        self::assertSame('warn', $said[0]);
        self::assertStringStartsWith('The connections to model providers could not be checked: ', $said[1]);
    }

    /** Core's own check says that there is no secret; this one goes on without an exception. */
    #[Test]
    public function no_secret_at_all_is_a_warning(): void
    {
        $this->store('01a2b000-0000-7000-8000-000000000001', 'Main', 'made-up-key-of-a-test');
        $this->set('APP_ENV', 'prod');
        $this->set('APP_SECRET', '');

        $said = $this->said();
        self::assertSame('warn', $said[0]);
        self::assertStringStartsWith('The connections to model providers could not be checked: APP_SECRET must be set', $said[1]);
    }

    private function store(string $id, string $name, string $key, string $site = ModelConnections::PLATFORM): void
    {
        $connection = new ModelConnection($id, $site, $name, 'gemini', '', ['one']);
        $this->stored->add($key === '' ? $connection : $connection->sealed((new ModelKeys())->seal($key, $connection), ModelKeys::mark()));
    }

    /** @return array{string, string} */
    private function said(): array
    {
        $result = ModelKeysDoctorCheck::verdict($this->stored, new ModelKeys());

        return [$result->status->value, $result->message];
    }
}
