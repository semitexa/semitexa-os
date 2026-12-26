<?php

declare(strict_types=1);

namespace Semitexa\Os\Domain\Exception;

use Semitexa\Os\Domain\Enum\ModelConnectionRefusal;

/** A connection to a model provider was left as it is; whoever asked is told why. */
final class ModelConnectionRefusedException extends \RuntimeException
{
    /** @param array<string, int|string> $params what the sentence names */
    public function __construct(
        public readonly ModelConnectionRefusal $refusal,
        public readonly array $params = [],
    ) {
        parent::__construct('The connection to a model provider is left as it is: ' . $refusal->value . '.');
    }
}
