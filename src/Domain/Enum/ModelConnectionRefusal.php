<?php

declare(strict_types=1);

namespace Semitexa\Os\Domain\Enum;

use Semitexa\Llm\Domain\Enum\LlmFailure;

/** Why a connection to a model provider stays as it is. Its sentence is in the packs, `os.providers.refused.<value>`. */
enum ModelConnectionRefusal: string
{
    case NoName = 'no-name';
    /** Names {max}. */
    case LongName = 'long-name';
    case NoSuchProvider = 'no-such-provider';
    case NoAddress = 'no-address';
    case NotAnAddress = 'not-an-address';
    /** A key goes to a host outside only over https. */
    case KeyOverHttp = 'key-over-http';
    /** The provider asks for a key there, and a connection of this kind has none. */
    case AsksForAKey = 'asks-for-a-key';
    case NoModel = 'no-model';
    /** Names {model}. */
    case NotAModel = 'not-a-model';
    /** Names {max}. */
    case TooManyModels = 'too-many-models';
    /** A task is to have {model}, which is not among the models of the connection. */
    case NotOneOfTheModels = 'not-one-of-the-models';
    case NoKey = 'no-key';
    /** The stored key was given for another provider or address, and goes nowhere else. */
    case KeyOfAnotherAddress = 'key-of-another-address';
    /** The app secret it was sealed with is not known any more. */
    case KeyDoesNotOpen = 'key-does-not-open';
    case NotAKey = 'not-a-key';
    case ChangedMeanwhile = 'changed-meanwhile';
    case Gone = 'gone';

    /** What the provider said when it was asked. */
    case KeyRefused = 'key-refused';
    /** Names {model}. */
    case ModelUnknown = 'model-unknown';
    case NoCredit = 'no-credit';
    case AskedTooOften = 'asked-too-often';
    case QuotaUsedUp = 'quota-used-up';
    case NoAnswer = 'no-answer';
    case ProviderFailed = 'provider-failed';
    case AnotherAnswer = 'another-answer';

    public static function ofProvider(LlmFailure $failure): self
    {
        return match ($failure) {
            LlmFailure::Unauthorized => self::KeyRefused,
            LlmFailure::Unconfigured => self::ModelUnknown,
            LlmFailure::NoCredit => self::NoCredit,
            LlmFailure::RateLimited => self::AskedTooOften,
            LlmFailure::QuotaExhausted => self::QuotaUsedUp,
            LlmFailure::Timeout, LlmFailure::Network => self::NoAnswer,
            LlmFailure::ServerError => self::ProviderFailed,
            LlmFailure::BadRequest, LlmFailure::Refused, LlmFailure::Malformed => self::AnotherAnswer,
        };
    }

    /** The field of the form it is about; '' = the connection as a whole. */
    public function field(): string
    {
        return match ($this) {
            self::NoName, self::LongName => 'name',
            self::NoSuchProvider => 'provider',
            self::NoAddress, self::NotAnAddress, self::KeyOverHttp, self::AsksForAKey => 'address',
            self::NoModel, self::NotAModel, self::TooManyModels, self::ModelUnknown => 'models',
            self::NotOneOfTheModels => 'routes',
            self::NoKey, self::KeyOfAnotherAddress, self::KeyDoesNotOpen, self::NotAKey, self::KeyRefused => 'apiKey',
            default => '',
        };
    }
}
