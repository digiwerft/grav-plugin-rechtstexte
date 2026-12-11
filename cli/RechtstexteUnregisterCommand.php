<?php
namespace Grav\Plugin\Console;

require_once __DIR__ . '/../classes/autoload.php';

use Grav\Plugin\Rechtstexte\ApiException;
use Grav\Plugin\Rechtstexte\Console\CommandBase;

/**
 * bin/plugin rechtstexte unregister
 *
 * Loescht den Client dieser Umgebung bei eRecht24 (DELETE) und danach client.json. Gibt es den Client dort nicht
 * mehr (404), wird nur die lokale Datei entfernt.
 */
class RechtstexteUnregisterCommand extends CommandBase
{
    protected function configure(): void
    {
        $this->setName('unregister')
            ->setDescription('Meldet diese Umgebung bei eRecht24 ab und löscht client.json');
    }

    protected function serve(): int
    {
        $this->boot();
        $client = $this->store->read('client');
        if (empty($client['client_id'])) {
            $this->io->writeln('Nicht angemeldet, nichts zu tun.');

            return 0;
        }
        try {
            $this->client()->deleteClient((int) $client['client_id']);
        } catch (ApiException $e) {
            if ($e->status !== 404) {
                $this->io->error($this->safe($e->getMessage()));

                return 1;
            }
            $this->io->note('Client ' . $client['client_id'] . ' war bei eRecht24 schon gelöscht.');
        }
        $this->store->delete('client');
        $this->io->success('Client ' . $client['client_id'] . ' abgemeldet, client.json gelöscht.');

        return 0;
    }
}
