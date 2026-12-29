<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Console\BaseCommand;
use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Os\Application\Service\OsReplies;
use Semitexa\Os\Application\Service\SkinStore;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Semitexa\Core\Tool\AsTool;
use Semitexa\Core\Tool\ToolConfirmation;
use Semitexa\Core\Tool\ToolArgumentPolicy;

/** Takes off this person's own skin: what they see then is the site's look, or the default (navy/cyan) one. */
#[AsCommand(
    name: 'os:reset-skin',
    description: 'Revert the OS interface to its default look (clear the active skin).',
)]
#[AsTool(
    name: 'reset-skin',
    summary: 'Take off your own skin: back to the site\'s look, or to the default one.',
    useWhen: 'The user wants to reset / undo / revert / remove the theme or skin, or go back to the default / original interface look (e.g. "reset the theme", "back to normal", "поверни стандартний вигляд").',
    avoidWhen: 'The user wants a NEW style (use design-skin).',
    destructive: false,
    confirmation: ToolConfirmation::Never,
    argumentPolicy: ToolArgumentPolicy::None,
    surfaces: ['web'],
)]
final class ResetSkinCommand extends BaseCommand
{
    #[InjectAsReadonly]
    protected SkinStore $skin;

    protected function configure(): void
    {
        $this->setName('os:reset-skin')
            ->setDescription('Revert the OS interface to its default look (clear the active skin).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->skin->clear();
        $output->writeln($this->lookNow());

        return Command::SUCCESS;
    }

    /** Asked after the reset: a site may share a look of its own, and that one shows then. The reset is kept by now, whatever this read comes to. */
    private function lookNow(): string
    {
        try {
            return $this->skin->css() === ''
                ? OsReplies::say('skin.default', [], 'Done — back to the default look.')
                : OsReplies::say('skin.site', [], 'Done — you have the site’s look now, the one it shares with everyone.');
        } catch (\Throwable $e) {
            StaticLoggerBridge::warning('os', 'The look after a skin was taken off could not be read.', ['exception' => $e::class, 'message' => $e->getMessage()]);

            return OsReplies::say('skin.off', [], 'Done — your own skin is off.');
        }
    }
}
