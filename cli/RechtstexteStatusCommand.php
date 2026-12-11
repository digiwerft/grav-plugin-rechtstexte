<?php
namespace Grav\Plugin\Console;

require_once __DIR__ . '/../classes/autoload.php';

use Grav\Common\Grav;
use Grav\Plugin\Rechtstexte\Additions;
use Grav\Plugin\Rechtstexte\Client;
use Grav\Plugin\Rechtstexte\Console\CommandBase;
use Grav\Plugin\Rechtstexte\Settings;
use Grav\Plugin\Rechtstexte\Store;

/**
 * bin/plugin rechtstexte status
 *
 * Je Typ: Stand bei eRecht24 (modified), letzter Abruf, letzter Fehler, Hinweise von eRecht24 als Text.
 * Dazu Client-Anmeldung und maskierte Schluessel und die eigenen Abschnitte aller Seiten (`rechtstexte.additions`).
 * Exit 1, wenn ein Typ einen Fehler hat, keine Kopie, oder ein eigener Abschnitt seinen Platz nicht findet.
 */
class RechtstexteStatusCommand extends CommandBase
{
    protected function configure(): void
    {
        $this->setName('status')
            ->setDescription('Zeigt Stand, letzten Abruf und Fehler je Rechtstext, Client-Anmeldung und maskierte Schlüssel');
    }

    protected function serve(): int
    {
        $this->boot();
        $s = $this->settings;
        $io = $this->io;

        $io->title('Rechtstexte — Status');
        $io->definitionList(
            ['API' => $s->baseUrl()],
            ['API-Schlüssel' => Settings::mask($s->apiKey()) . ' — ' . $s->keySource('api')],
            ['Plugin-Schlüssel' => Settings::mask($s->pluginKey()) . ' — ' . $s->keySource('plugin')],
            ['Ablage' => $this->store->dir()],
            ['Push-Route' => $s->pushRoute()],
            ['Höchstalter' => $s->maxAge() . ' s'],
        );

        $client = $this->store->read('client');
        if ($client && !empty($client['client_id'])) {
            $io->writeln(sprintf('Client: <info>%s</info> · %s · angemeldet %s · Secret %s',
                $client['client_id'], $client['push_uri'] ?? '?', $client['registered_at'] ?? '?',
                Settings::mask((string) ($client['secret'] ?? ''))));
        } else {
            $io->writeln('Client: <comment>nicht angemeldet</comment> (Push aus; `register` meldet an)');
        }
        $io->newLine();

        $rows = [];
        $notes = [];
        $bad = false;
        foreach (Client::TEXT_TYPES as $type) {
            $r = $this->store->read($type);
            $err = $r['last_error'] ?? null;
            $has = Store::hasCopy($r);
            $bad = $bad || $err || !$has;
            $langs = $has ? implode('/', array_keys(array_filter(
                ['de' => Store::hasText($r['html_de'] ?? ''), 'en' => Store::hasText($r['html_en'] ?? '')]))) : '—';
            $rows[] = [
                $type,
                $has ? $langs : '<comment>keine Kopie</comment>',
                $r['modified'] ?? '—',
                $r['fetched_at'] ?? '—',
                $err ? '<error>' . $this->safe(sprintf('%s%s: %s', $err['at'] ?? '',
                    isset($err['status']) ? ' HTTP ' . $err['status'] : '', $err['message'] ?? '')) . '</error>' : '—',
            ];
            $warn = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) ($r['warnings'] ?? '')),
                ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            if ($warn !== '') {
                $notes[] = $type . ': ' . $warn;
            }
        }
        $io->table(['Typ', 'Sprachen', 'modified (eRecht24)', 'fetched_at', 'last_error'], $rows);

        if ($notes) {
            $io->section('Hinweise von eRecht24');
            $io->listing(array_map(fn ($n) => $this->safe($n), $notes));
        }

        // Eigene Abschnitte: wo landen sie im aktuellen Text? Nicht gefunden = am Ende, zaehlt als Problem.
        $grav = Grav::instance();
        $pagesDir = (string) $grav['locator']->findResource('page://', true);
        $default = (string) ($grav['language']->getDefault() ?: 'de');
        $pages = Additions::scanPages($pagesDir, $default);
        if ($pages) {
            $rows = [];
            foreach ($pages as $p) {
                $r = $this->store->read($p['type']);
                $html = (string) ($r['html_' . $p['lang']] ?? '');
                if (!Store::hasText($html)) {
                    $html = (string) ($r['html_' . $this->settings->fallbackLang()] ?? '');
                }
                foreach (Additions::check($html, $p['additions']) as $c) {
                    $status = match ($c['status']) {
                        Additions::MISSING => '<error>nicht gefunden — steht am Ende</error>',
                        Additions::BY_NAME => '<comment>per Name gefunden (Kapitel umbenannt?)</comment>',
                        default => '<info>gefunden</info>',
                    };
                    $bad = $bad || $c['status'] === Additions::MISSING;
                    $rows[] = [$p['file'], $p['type'] . '/' . $p['lang'], $c['section'] ?: '—', $status,
                        $c['status'] === Additions::MISSING ? '—' : $c['at']];
                }
            }
            $io->section('Eigene Abschnitte');
            $io->table(['Seite', 'Text', 'Abschnitt', 'Status', 'Stelle'], $rows);
        }

        return $bad ? 1 : 0;
    }
}

