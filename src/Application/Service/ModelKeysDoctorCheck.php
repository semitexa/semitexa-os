<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Attribute\AsDoctorCheck;
use Semitexa\Core\Contract\DoctorCheckInterface;
use Semitexa\Core\Security\DecryptionException;
use Semitexa\Core\Support\DoctorResult;
use Semitexa\Os\Domain\Model\ModelConnection;

/**
 * Whether the keys of the stored connections to model providers, the platform's and the sites', open with the app
 * secret there is, and whether any needs the former one still: only when none does may APP_SECRET_PREVIOUS go.
 */
#[AsDoctorCheck(name: 'os.model-keys', package: 'semitexa/os')]
final class ModelKeysDoctorCheck implements DoctorCheckInterface
{
    public function run(): DoctorResult
    {
        return self::verdict(new ModelConnections(), new ModelKeys());
    }

    public static function verdict(ModelConnections $stored, ModelKeys $keys): DoctorResult
    {
        $closed = $former = [];
        try {
            $connections = $stored->everywhere();
            foreach ($connections as $connection) {
                $site = $connection->getSite();
                $name = '"' . $connection->getName() . '"' . ($site === ModelConnections::PLATFORM ? '' : ' of the site ' . $site);
                if (!self::opens($connection, $keys)) {
                    $closed[] = $name;
                } elseif ($connection->hasKey() && $connection->getSealedWith() !== ModelKeys::mark()) {
                    $former[] = $name;
                }
            }
        } catch (\Throwable $e) {
            return DoctorResult::warn('The connections to model providers could not be checked: ' . $e->getMessage());
        }
        if ($connections === []) {
            return DoctorResult::skip('No connection to a model provider is stored: the models of the .env are used, if any are set.');
        }
        if ($closed !== []) {
            return DoctorResult::fail(
                'APP_SECRET is not the one these keys were stored with: ' . implode(', ', $closed) . '. Their providers cannot be asked.',
                'Put the former secret into APP_SECRET_PREVIOUS and the keys are stored anew at their next use, or paste them again in the OS window "AI providers".',
            );
        }

        return $former === []
            ? DoctorResult::pass(count($connections) . ' stored, and every key opens with APP_SECRET alone.')
            : DoctorResult::warn(
                'These keys open only with the former secret still, so it has to stay in APP_SECRET_PREVIOUS: ' . implode(', ', $former) . '.',
                'A key is stored anew when it is used, the platform\'s also when the OS window "AI providers" is opened. One that was used and still stands here could not be written: the log says why.',
            );
    }

    private static function opens(ModelConnection $connection, ModelKeys $keys): bool
    {
        try {
            return !$connection->hasKey() || $keys->open($connection) !== '';
        } catch (DecryptionException) {
            return false;
        }
    }
}
