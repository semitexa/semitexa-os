<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Attribute\AsDoctorCheck;
use Semitexa\Core\Contract\DoctorCheckInterface;
use Semitexa\Core\Security\DecryptionException;
use Semitexa\Core\Support\DoctorResult;
use Semitexa\Os\Domain\Model\ModelConnection;

/** Whether the keys of the stored connections to model providers still open with the app secret there is. */
#[AsDoctorCheck(name: 'os.model-keys', package: 'semitexa/os')]
final class ModelKeysDoctorCheck implements DoctorCheckInterface
{
    // The console builds a check without a container.
    public function __construct(private readonly ModelConnections $stored = new ModelConnections(), private readonly ModelKeys $keys = new ModelKeys()) {}

    public function run(): DoctorResult
    {
        try {
            $connections = $this->stored->of(ModelConnections::PLATFORM);
            $closed = [];
            foreach ($connections as $connection) {
                if (!$this->opens($connection)) {
                    $closed[] = '"' . $connection->getName() . '"';
                }
            }
        } catch (\Throwable $e) {
            return DoctorResult::warn('The connections to model providers could not be checked: ' . $e->getMessage());
        }
        if ($connections === []) {
            return DoctorResult::skip('No connection to a model provider is stored: the models of the .env are used, if any are set.');
        }

        return $closed === []
            ? DoctorResult::pass(count($connections) . ' stored, and every key opens.')
            : DoctorResult::fail(
                'APP_SECRET is not the one these keys were stored with: ' . implode(', ', $closed) . '. Their providers cannot be asked.',
                'Put the former secret into APP_SECRET_PREVIOUS and the keys are stored anew at their next use, or paste them again in the OS window "AI providers".',
            );
    }

    private function opens(ModelConnection $connection): bool
    {
        try {
            return !$connection->hasKey() || $this->keys->open($connection) !== '';
        } catch (DecryptionException) {
            return false;
        }
    }
}
