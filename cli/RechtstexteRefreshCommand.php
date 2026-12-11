<?php
namespace Grav\Plugin\Console;

require_once __DIR__ . '/../classes/autoload.php';

use Grav\Plugin\Rechtstexte\Console\CommandBase;
use Symfony\Component\Console\Input\InputArgument;

/**
 * bin/plugin rechtstexte refresh [imprint|privacyPolicy|privacyPolicySocialMedia]
 *
 * Holt einen oder alle Texte. Ein Fehler laesst die letzte Kopie stehen. Exit 1, sobald ein Abruf fehlschlaegt.
 */
class RechtstexteRefreshCommand extends CommandBase
{
    protected function configure(): void
    {
        $this->setName('refresh')
            ->setDescription('Holt die Rechtstexte von eRecht24 (alle oder einen Typ)')
            ->addArgument('type', InputArgument::OPTIONAL, 'imprint, privacyPolicy oder privacyPolicySocialMedia');
    }

    protected function serve(): int
    {
        $this->boot();
        $types = $this->types($this->input->getArgument('type'));
        if ($types === null) {
            return 2;
        }

        $refresher = $this->refresher();
        $failed = 0;
        foreach ($types as $type) {
            $r = $refresher->refresh($type);
            if ($r['ok']) {
                $this->io->writeln(sprintf('<info>✓</info> %s %s', $type, $r['changed'] ? 'aktualisiert' : 'unverändert'));
            } else {
                $failed++;
                $this->io->writeln(sprintf('<error>✗</error> %s: %s', $type, $this->safe((string) $r['error'])));
            }
        }

        return $failed ? 1 : 0;
    }
}
