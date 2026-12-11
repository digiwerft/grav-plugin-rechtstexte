<?php
namespace Grav\Plugin\Console;

require_once __DIR__ . '/../classes/autoload.php';

use Grav\Common\Grav;
use Grav\Plugin\Rechtstexte\ApiException;
use Grav\Plugin\Rechtstexte\Console\CommandBase;
use Grav\Plugin\Rechtstexte\Settings;
use Symfony\Component\Console\Input\InputOption;

/**
 * bin/plugin rechtstexte register --url=https://www.example.org
 *
 * Meldet diese Umgebung bei eRecht24 fuer Push-Nachrichten an. push_uri = --url (oder system.custom_base_url) plus
 * push_route. Gibt es schon eine client_id, wird der Client per PUT aktualisiert (neues Secret), sonst per POST
 * angelegt. Hoechstens 3 Clients je eRecht24-Projekt.
 */
class RechtstexteRegisterCommand extends CommandBase
{
    protected function configure(): void
    {
        $this->setName('register')
            ->setDescription('Meldet diese Umgebung bei eRecht24 für Push-Nachrichten an (oder erneuert das Secret)')
            ->addOption('url', null, InputOption::VALUE_REQUIRED,
                'Öffentliche Basis-URL der Website, z. B. https://www.example.org (Standard: system.custom_base_url)');
    }

    protected function serve(): int
    {
        $this->boot();
        $io = $this->io;

        $base = (string) ($this->input->getOption('url')
            ?: Grav::instance()['config']->get('system.custom_base_url', ''));
        $base = rtrim(trim($base), '/');
        if (!preg_match('#^https?://[^/\s]+#i', $base)) {
            $io->error('Basis-URL fehlt: --url=https://… angeben oder system.custom_base_url setzen.');

            return 2;
        }
        $pushUri = $base . $this->settings->pushRoute();
        $payload = [
            'push_uri' => $pushUri,
            'push_method' => 'POST',
            'cms' => 'Grav',
            'cms_version' => defined('GRAV_VERSION') ? GRAV_VERSION : '',
            'plugin_name' => 'rechtstexte',
        ];

        $api = $this->client();
        $existing = $this->store->read('client');
        try {
            if (!empty($existing['client_id'])) {
                try {
                    $res = $api->updateClient((int) $existing['client_id'], $payload);
                    $id = (int) $existing['client_id'];
                    $how = 'aktualisiert (PUT, neues Secret)';
                } catch (ApiException $e) {
                    if ($e->status !== 404) {
                        throw $e;
                    }
                    $io->note('Client ' . $existing['client_id'] . ' gibt es bei eRecht24 nicht mehr, lege neu an.');
                    $res = $api->createClient($payload);
                    $id = (int) ($res['client_id'] ?? 0);
                    $how = 'neu angelegt (POST)';
                }
            } else {
                $res = $api->createClient($payload);
                $id = (int) ($res['client_id'] ?? 0);
                $how = 'angelegt (POST)';
            }
        } catch (ApiException $e) {
            $hint = match ($e->status) {
                403 => ' — Das Projekt hat schon 3 Clients. Alte Clients prüfen (GET /clients) und nicht mehr benötigte abmelden.',
                409 => ' — Diese push_uri ist schon registriert, vermutlich von dieser Umgebung ohne lokale client.json. '
                    . 'Clients prüfen (GET /clients) und den alten abmelden.',
                default => '',
            };
            $io->error($this->safe($e->getMessage()) . $hint);

            return 1;
        }

        $secret = (string) ($res['secret'] ?? '');
        if ($id <= 0 || $secret === '') {
            $io->error('Antwort ohne client_id oder secret.');

            return 1;
        }
        $this->store->write('client', [
            'client_id' => $id,
            'secret' => $secret,
            'push_uri' => $pushUri,
            'registered_at' => date('c'),
        ]);
        $io->success(sprintf('Client %d %s · %s · Secret %s', $id, $how, $pushUri, Settings::mask($secret)));

        return 0;
    }
}
