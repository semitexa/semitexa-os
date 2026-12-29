<?php

declare(strict_types=1);

namespace Semitexa\Os\Domain\Exception;

/** No access token was made, and the message is for the person who asked. Any other failure is not, a database's least of all. */
final class TokenRefusedException extends \RuntimeException {}
