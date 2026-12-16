<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Attribute\AsDoctorCheck;
use Semitexa\Core\Contract\DoctorCheckInterface;
use Semitexa\Core\Environment;
use Semitexa\Core\Support\DoctorResult;
use Semitexa\Platform\User\Application\Service\MailPasswordResetMailer;

/**
 * Whether a site could open self-registration here (OsRegistration): the
 * built-in sign-up mailer needs the page its link opens, and without it
 * Settings refuses to open registration. Said here before an admin finds out.
 */
#[AsDoctorCheck(name: 'os.registration', package: 'semitexa/os')]
final class OsRegistrationDoctorCheck implements DoctorCheckInterface
{
    public function run(): DoctorResult
    {
        return self::verdict((string) Environment::getEnvValue('PLATFORM_USER_VERIFY_URL'));
    }

    public static function verdict(string $verifyUrl): DoctorResult
    {
        if (MailPasswordResetMailer::validTemplate($verifyUrl)) {
            $host = (string) parse_url($verifyUrl, PHP_URL_HOST);

            // One URL for the install, so one site: another would mail its people a link to this one.
            return DoctorResult::pass('Self-registration can be opened only on the site at ' . strtolower($host) . ': confirmation links go to ' . $verifyUrl . '.');
        }

        // Closed is the default, so this is no failure: it says what opening needs.
        return DoctorResult::skip(
            'No site can open self-registration: no mailer, the confirmation link has no page '
            . '(PLATFORM_USER_VERIFY_URL is ' . ($verifyUrl === '' ? 'unset' : 'not an absolute URL with {token}') . '). '
            . 'To open it, set PLATFORM_USER_VERIFY_URL=https://<site>/os/signup/confirm?token={token}.',
        );
    }
}
