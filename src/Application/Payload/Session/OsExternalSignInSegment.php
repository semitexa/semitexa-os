<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Session;

use Semitexa\Core\Session\Attribute\SessionSegment;

/** What the person was after when they were sent off to a provider, for when they are back. */
#[SessionSegment('os_external_sign_in')]
final class OsExternalSignInSegment
{
    /** The account they were adding a way to sign in to; '' where they were signing in. */
    private string $connectTo = '';

    /** Where they were heading, a path of this host; '' for the shell. */
    private string $next = '';

    /** Where whoever is asked about an account now was heading ({@see \Semitexa\Os\Application\Service\OsAdminSession::asksToConnect()}): a later start leaves it alone. */
    private string $afterwards = '';

    /** The language of the page they left: the address a provider sends back to names none. */
    private string $language = '';

    /** What that page spoke. The same, but where its address names no language: a cookie or the browser does then. */
    private string $spoken = '';

    public static function of(string $connectTo, string $next, string $language, string $afterwards = '', string $spoken = ''): self
    {
        $segment = new self();
        $segment->connectTo = $connectTo;
        $segment->next = $next;
        $segment->language = $language;
        $segment->afterwards = $afterwards;
        $segment->spoken = $spoken;

        return $segment;
    }

    public function getConnectTo(): string
    {
        return $this->connectTo;
    }

    public function setConnectTo(string $connectTo): void
    {
        $this->connectTo = $connectTo;
    }

    public function getNext(): string
    {
        return $this->next;
    }

    public function setNext(string $next): void
    {
        $this->next = $next;
    }

    public function getAfterwards(): string
    {
        return $this->afterwards;
    }

    public function setAfterwards(string $afterwards): void
    {
        $this->afterwards = $afterwards;
    }

    public function getLanguage(): string
    {
        return $this->language;
    }

    public function setLanguage(string $language): void
    {
        $this->language = $language;
    }

    public function getSpoken(): string
    {
        return $this->spoken;
    }

    public function setSpoken(string $spoken): void
    {
        $this->spoken = $spoken;
    }
}
