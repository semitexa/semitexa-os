<?php

declare(strict_types=1);

namespace Semitexa\Os\Domain\Model;

/**
 * A way to a model provider as the console keeps it: what an LlmConnection of semitexa/llm says, with the key sealed.
 * The one in use is the last one chosen, else the oldest: another waits until it is chosen.
 */
final readonly class ModelConnection
{
    /**
     * @param string $site the site it belongs to; '' = the platform: every site without one of its own
     * @param string $provider the kind of provider, as semitexa/llm names it
     * @param string $address '' = the provider's own
     * @param non-empty-list<string> $models the main one first
     * @param string $sealedKey '' = there is none
     * @param string $sealedWith which app secret sealed it (ModelKeys::mark())
     * @param string $keySetBy the account that gave the key; '' = whoever sits at a machine without a sign-in
     * @param int $chosenAt when it was chosen, in microseconds; 0 = never
     * @param array<string, string> $routes the model of its own a task has (the route it asks by => the model); the others get the main one
     * @param int $revision one more with each change: nothing remembered of the old one is held against the new, and nothing is saved over a change its author has not seen
     */
    public function __construct(
        private string $id,
        private string $site,
        private string $name,
        private string $provider,
        private string $address,
        private array $models,
        private string $sealedKey = '',
        private string $sealedWith = '',
        private ?\DateTimeImmutable $keySetAt = null,
        private string $keySetBy = '',
        private int $chosenAt = 0,
        private int $revision = 0,
        private array $routes = [],
    ) {}

    public function getId(): string
    {
        return $this->id;
    }

    public function getSite(): string
    {
        return $this->site;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getProvider(): string
    {
        return $this->provider;
    }

    public function getAddress(): string
    {
        return $this->address;
    }

    /** @return non-empty-list<string> */
    public function getModels(): array
    {
        return $this->models;
    }

    /** @return array<string, string> */
    public function getRoutes(): array
    {
        return $this->routes;
    }

    public function hasKey(): bool
    {
        return $this->sealedKey !== '';
    }

    public function getSealedKey(): string
    {
        return $this->sealedKey;
    }

    public function getSealedWith(): string
    {
        return $this->sealedWith;
    }

    public function getKeySetAt(): ?\DateTimeImmutable
    {
        return $this->keySetAt;
    }

    public function getKeySetBy(): string
    {
        return $this->keySetBy;
    }

    public function getChosenAt(): int
    {
        return $this->chosenAt;
    }

    public function getRevision(): int
    {
        return $this->revision;
    }

    public function sealed(string $key, string $with): self
    {
        return new self($this->id, $this->site, $this->name, $this->provider, $this->address, $this->models, $key, $with, $this->keySetAt, $this->keySetBy, $this->chosenAt, $this->revision, $this->routes);
    }

    public function chosen(int $at): self
    {
        return new self($this->id, $this->site, $this->name, $this->provider, $this->address, $this->models, $this->sealedKey, $this->sealedWith, $this->keySetAt, $this->keySetBy, $at, $this->revision, $this->routes);
    }
}
