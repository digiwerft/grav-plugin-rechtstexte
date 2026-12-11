<?php
namespace Grav\Plugin\Rechtstexte\Console;

use Grav\Common\Grav;
use Grav\Console\ConsoleCommand;
use Grav\Plugin\Rechtstexte\Client;
use Grav\Plugin\Rechtstexte\Refresher;
use Grav\Plugin\Rechtstexte\Settings;
use Grav\Plugin\Rechtstexte\Store;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Gemeinsame Grundlage der Befehle unter `bin/plugin rechtstexte …`. Sie laufen auch bei abgeschaltetem Plugin
 * (Diagnose), lesen aber immer die Config der gewaehlten Umgebung (`--env`).
 */
abstract class CommandBase extends ConsoleCommand
{
    protected SymfonyStyle $io;
    protected Settings $settings;
    protected Store $store;

    protected function boot(): void
    {
        $this->initializePlugins();
        $this->io = new SymfonyStyle($this->input, $this->output);
        $this->settings = Settings::fromGrav();
        $this->store = Store::fromGrav();
    }

    protected function client(): Client
    {
        return $this->settings->client();
    }

    protected function refresher(): Refresher
    {
        return new Refresher($this->client(), $this->store, $this->settings, Grav::instance()['log'] ?? null);
    }

    /** Typ-Argument pruefen; null = alle. */
    protected function types(?string $type, array $allowed = Client::TEXT_TYPES): ?array
    {
        if ($type === null || $type === '') {
            return $allowed;
        }
        if (!in_array($type, $allowed, true)) {
            $this->io->error('Unbekannter Typ "' . $type . '". Erlaubt: ' . implode(', ', $allowed));

            return null;
        }

        return [$type];
    }

    /** Fremdtext fuer die Ausgabe: Schluessel maskiert. */
    protected function safe(string $text): string
    {
        return $this->settings->redact($text);
    }
}
