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
        self::assertSame(['pass', '2 stored, and every key opens.'], $this->said());

        $this->set('APP_SECRET', 'made-up-secret-of-a-test-two');
        $this->store('01a2b000-0000-7000-8000-000000000003', 'New', 'made-up-key-of-a-test');
        self::assertSame(['fail', 'APP_SECRET is not the one these keys were stored with: "Main". Their providers cannot be asked.'], $this->said());

        $this->set('APP_SECRET_PREVIOUS', 'made-up-secret-of-a-test-one');
        self::assertSame(['pass', '3 stored, and every key opens.'], $this->said());
    }

    #[Test]
    public function a_database_that_does_not_answer_is_a_warning(): void
    {
        $this->orm->getAdapter()->execute('ALTER TABLE os_model_connection RENAME COLUMN tenant_id TO another');

        self::assertSame('warn', $this->said()[0]);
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

    private function store(string $id, string $name, string $key): void
    {
        $connection = new ModelConnection($id, ModelConnections::PLATFORM, $name, 'gemini', '', ['one']);
        $this->stored->add($key === '' ? $connection : $connection->sealed((new ModelKeys())->seal($key, $connection), ModelKeys::mark()));
    }

    /** @return array{string, string} */
    private function said(): array
    {
        $result = (new ModelKeysDoctorCheck($this->stored))->run();

        return [$result->status->value, $result->message];
    }
}
