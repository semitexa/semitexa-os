<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Session;

use Semitexa\Core\Session\Attribute\SessionSegment;

/**
 * What an application asked at /oauth/authorize, kept here while the person signs in and answers
 * ({@see \Semitexa\Os\Application\Service\OsAgentConnection}): never carried in an address, where
 * it could be changed between the check and the answer.
 */
#[SessionSegment('os_agent_request')]
final class OsAgentRequestSegment
{
    private string $id = '';

    /** The checked parameters, as JSON. */
    private string $query = '';

    private int $askedAt = 0;

    /** Why the last one was refused, to be said once: the key of the text, said in the language of whoever reads it. */
    private string $refusal = '';

    /** What the check itself said, in its own English: for the application's developer. */
    private string $detail = '';

    public function getId(): string
    {
        return $this->id;
    }

    public function setId(string $id): void
    {
        $this->id = $id;
    }

    public function getQuery(): string
    {
        return $this->query;
    }

    public function setQuery(string $query): void
    {
        $this->query = $query;
    }

    public function getAskedAt(): int
    {
        return $this->askedAt;
    }

    public function setAskedAt(int $askedAt): void
    {
        $this->askedAt = $askedAt;
    }

    public function getRefusal(): string
    {
        return $this->refusal;
    }

    public function setRefusal(string $refusal): void
    {
        $this->refusal = $refusal;
    }

    public function getDetail(): string
    {
        return $this->detail;
    }

    public function setDetail(string $detail): void
    {
        $this->detail = $detail;
    }
}
