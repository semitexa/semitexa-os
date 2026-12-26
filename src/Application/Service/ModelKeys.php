<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Security\AppSecret;
use Semitexa\Core\Security\DecryptionException;
use Semitexa\Core\Security\EncrypterInterface;
use Semitexa\Core\Security\SodiumEncrypter;
use Semitexa\Os\Domain\Model\ModelConnection;

/**
 * Seals the key of a connection with the app secret, and opens it.
 *
 * What the key was given for is a part of the seal: whose connection it is, the kind of provider and the address. A
 * row whose address somebody changed in the database does not open, so a key goes nowhere but where it was tried.
 */
#[AsService]
final class ModelKeys
{
    #[InjectAsReadonly]
    protected EncrypterInterface $encrypter;

    public function seal(#[\SensitiveParameter] string $key, ModelConnection $for): string
    {
        return $this->encrypter()->encrypt($key, self::context($for));
    }

    /** @throws DecryptionException the app secret it was sealed with is not known any more, or the row was changed by hand */
    public function open(ModelConnection $connection): string
    {
        return $this->encrypter()->decrypt($connection->getSealedKey(), self::context($connection));
    }

    /**
     * $connection as it is to be stored with $key: under the app secret in use. What was read before a rotation still
     * has the seal of the former one; written back, it would undo the new seal the row has got meanwhile.
     */
    public function sealedNow(ModelConnection $connection, #[\SensitiveParameter] string $key): ModelConnection
    {
        return $connection->getSealedWith() === self::mark() ? $connection : $connection->sealed($this->seal($key, $connection), self::mark());
    }

    /** Says which app secret is the current one, and nothing of the secret itself: a key with another mark is sealed anew. */
    public static function mark(): string
    {
        return substr(bin2hex(AppSecret::derive(AppSecret::current(), 'os.model-key.mark')), 0, 16);
    }

    private static function context(ModelConnection $of): string
    {
        return 'os.model-key:' . json_encode([$of->getId(), $of->getSite(), $of->getProvider(), $of->getAddress()], JSON_THROW_ON_ERROR);
    }

    private function encrypter(): EncrypterInterface
    {
        return $this->encrypter ??= new SodiumEncrypter(); // system:doctor builds its checks without a container
    }
}
