<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Attribute\AsDoctorCheck;
use Semitexa\Core\Contract\DoctorCheckInterface;
use Semitexa\Core\Environment;
use Semitexa\Core\Support\DoctorResult;

/** Where the providers send people back to ({@see OsExternalSignIn}): with a wrong address the buttons are not there, and no page says why. */
#[AsDoctorCheck(name: 'os.external-sign-in', package: 'semitexa/os')]
final class OsExternalSignInDoctorCheck implements DoctorCheckInterface
{
    public function run(): DoctorResult
    {
        return self::verdict((string) Environment::getEnvValue(OsExternalSignIn::URL));
    }

    public static function verdict(string $url): DoctorResult
    {
        $problem = OsExternalSignIn::problem($url);

        return match (true) {
            $problem === null => DoctorResult::pass('The console offers the installed sign-in providers on ' . strtolower((string) parse_url($url, PHP_URL_HOST)) . ' only; each sends people back to ' . $url . '.'),
            // Nobody has to offer any.
            $url === '' => DoctorResult::skip('The console offers no sign-in through a provider: ' . $problem . '. To offer the installed ones, set it to https://<site>/os/sign-in/{provider}/callback.'),
            default => DoctorResult::warn('The console offers no sign-in through a provider: ' . $problem . '. It has to be https://<site>/os/sign-in/{provider}/callback.'),
        };
    }
}
