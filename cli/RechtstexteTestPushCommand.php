<?php
namespace Grav\Plugin\Console;

require_once __DIR__ . '/../classes/autoload.php';

use Grav\Plugin\Rechtstexte\ApiException;
use Grav\Plugin\Rechtstexte\Client;
use Grav\Plugin\Rechtstexte\Console\CommandBase;
use Symfony\Component\Console\Input\InputArgument;

/**
 * bin/plugin rechtstexte test-push [ping|message|imprint|privacyPolicy|privacyPolicySocialMedia]
 *
 * Bittet eRecht24, einen Test-Push an die angemeldete push_uri zu schicken (Standard: ping).
 */
class RechtstexteTestPushCommand extends CommandBase
{
    protected function configure(): void
    {
        $this->setName('test-push')
            ->setDescription('Lässt eRecht24 einen Test-Push an diese Umgebung schicken')
            ->addArgument('type', InputArgument::OPTIONAL, implode(', ', Client::PUSH_TYPES), 'ping');
    }

    protected function serve(): int
    {
        $this->boot();
        $types = $this->types($this->input->getArgument('type'), Client::PUSH_TYPES);
        if ($types === null) {
            return 2;
        }
        $client = $this->store->read('client');
        if (empty($client['client_id'])) {
            $this->io->error('Nicht angemeldet — zuerst `register`.');

            return 1;
        }
        try {
            $this->client()->testPush((int) $client['client_id'], $types);
        } catch (ApiException $e) {
            $this->io->error($this->safe($e->getMessage()));

            return 1;
        }
        $this->io->success('Test-Push ' . implode(', ', $types) . ' an ' . ($client['push_uri'] ?? '?') . ' erfolgreich.');

        return 0;
    }
}
