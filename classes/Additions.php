<?php
namespace Grav\Plugin\Rechtstexte;

use RocketTheme\Toolbox\File\MarkdownFile;

/**
 * Eigene Abschnitte in einem Rechtstext (Port von digiwerft/contao-er24-custom-sections).
 *
 * Frontmatter der Seite, je Sprachdatei:
 *
 *   rechtstexte:
 *     type: privacyPolicy
 *     additions:
 *       - section: 'Allgemeine Hinweise und Pflichtinformationen / Empfänger von personenbezogenen Daten'
 *         position: after            # after (Standard): hinter dem Abschnitt samt Unterabschnitten; before: davor
 *         title: Gutschein-Shop      # optional, Ueberschrift der Ergaenzung
 *         content: |                 # Markdown
 *           Text …
 *
 * `section` ist der Pfad der Ueberschriften unterhalb des Dokumenttitels, Segmente mit `/` getrennt. Nummern
 * („2.“) und Gross-/Kleinschreibung zaehlen nicht, die Slug-Form aus Contao
 * (`allgemeine-hinweise-und-pflichtinformationen/empfänger-von-personenbezogenen-daten`) geht ebenso.
 *
 * Eingefuegt wird erst bei der Ausgabe, an Ueberschriften-Grenzen; die Kopie bleibt byte-gleich. Die Ueberschrift der
 * Ergaenzung bekommt die Ebene des gewaehlten Abschnitts, Ueberschriften im Markdown kommen darunter.
 *
 * Wenn eRecht24 den Text aendert (wie in Contao):
 *   - Kapitel umnummeriert        -> gefunden, Nummern zaehlen nicht
 *   - Kapitel umbenannt           -> Abschnitt ueber seinen Namen gefunden, sofern eindeutig (Status: Hinweis)
 *   - Abschnitt umbenannt/entfernt -> Ergaenzung NICHT verworfen, sondern ans Ende; Log-Eintrag und Status
 */
final class Additions
{
    public const FOUND = 'gefunden';
    public const BY_NAME = 'per Name gefunden';
    public const MISSING = 'nicht gefunden';

    /** Abschnittspfad -> Schluessel wie in LegalTextDocument (Slugs je Segment). */
    public static function key(string $section): string
    {
        $parts = preg_split('#\s*(?:/|›|>)\s*#u', trim($section)) ?: [];
        $slugs = array_filter(array_map([LegalTextDocument::class, 'slugify'], $parts), static fn ($s) => $s !== '');

        return implode('/', $slugs);
    }

    /**
     * @return list<array{section:string, key:string, position:string, title:string, content:string}>
     */
    public static function normalize(mixed $additions): array
    {
        if (!is_array($additions)) {
            return [];
        }
        $out = [];
        foreach ($additions as $a) {
            if (!is_array($a)) {
                continue;
            }
            $section = trim((string) ($a['section'] ?? ''));
            $title = trim((string) ($a['title'] ?? ''));
            $content = (string) ($a['content'] ?? '');
            if ($title === '' && trim($content) === '') {
                continue;
            }
            $position = strtolower((string) ($a['position'] ?? 'after'));
            $out[] = [
                'section' => $section,
                'key' => self::key($section),
                'position' => $position === LegalTextDocument::POSITION_BEFORE
                    ? LegalTextDocument::POSITION_BEFORE : LegalTextDocument::POSITION_AFTER,
                'title' => $title,
                'content' => $content,
            ];
        }

        return $out;
    }

    /**
     * Wo landet jede Ergaenzung? Ohne Ausgabe, fuer `status`.
     *
     * @return list<array{section:string, status:string, at:string}>
     */
    public static function check(string $html, mixed $additions): array
    {
        $doc = new LegalTextDocument($html);

        return array_map(static function (array $a) use ($doc) {
            $h = $doc->resolve($a['key']);

            return [
                'section' => $a['section'],
                'status' => $h === null ? self::MISSING : ($h->key === $a['key'] ? self::FOUND : self::BY_NAME),
                'at' => $h === null ? 'am Ende' : $a['position'] . ' „' . $h->getTrailLabel() . '“',
            ];
        }, self::normalize($additions));
    }

    /**
     * Fuegt die Ergaenzungen ein.
     *
     * @param callable(string):string $markdown  Markdown -> HTML (gesaeubert)
     * @return array{html:string, report:list<array{section:string, status:string, at:string}>}
     */
    public static function apply(string $html, mixed $additions, callable $markdown): array
    {
        $list = self::normalize($additions);
        if ($list === []) {
            return ['html' => $html, 'report' => []];
        }
        $doc = new LegalTextDocument($html);
        $anchors = $doc->getAnchors();
        $top = $anchors ? min(array_map(static fn (Heading $h) => $h->level, $anchors)) : 2;

        $insertions = [];
        $report = [];
        foreach ($list as $a) {
            $h = $doc->resolve($a['key']);
            if ($h === null) {
                $level = min(6, $top + ($a['key'] === '' ? 0 : substr_count($a['key'], '/')));
                $insertions[] = [$doc->getEndOffset(), self::section($a, $level, $markdown)];
                $report[] = ['section' => $a['section'], 'status' => self::MISSING, 'at' => 'am Ende'];
                continue;
            }
            $insertions[] = [$doc->getInsertOffset($h, $a['position']), self::section($a, $h->level, $markdown)];
            $report[] = [
                'section' => $a['section'],
                'status' => $h->key === $a['key'] ? self::FOUND : self::BY_NAME,
                'at' => $a['position'] . ' „' . $h->getTrailLabel() . '“',
            ];
        }

        return ['html' => $doc->insert($insertions), 'report' => $report];
    }

    /**
     * Seiten mit Ergaenzungen finden (fuer `status`): jede .md-Datei mit `rechtstexte.type` und `rechtstexte.additions`.
     * Die Sprache kommt aus dem Dateinamen (`name.de.md`), sonst `$defaultLang`.
     *
     * @return list<array{file:string, lang:string, type:string, additions:array}>
     */
    public static function scanPages(string $pagesDir, string $defaultLang): array
    {
        if (!is_dir($pagesDir)) {
            return [];
        }
        $found = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($pagesDir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'md') {
                continue;
            }
            $path = $file->getPathname();
            if (!str_contains((string) file_get_contents($path, false, null, 0, 65536), 'additions')) {
                continue;
            }
            $header = MarkdownFile::instance($path)->header();
            $rt = $header['rechtstexte'] ?? null;
            if (!is_array($rt) || empty($rt['type']) || empty($rt['additions'])) {
                continue;
            }
            $lang = preg_match('/\.([a-z]{2})\.md$/', $path, $m) ? $m[1] : $defaultLang;
            $found[] = [
                'file' => substr($path, strlen(rtrim($pagesDir, '/')) + 1),
                'lang' => $lang,
                'type' => (string) $rt['type'],
                'additions' => (array) $rt['additions'],
            ];
        }
        usort($found, static fn ($a, $b) => strcmp($a['file'], $b['file']));

        return $found;
    }

    private static function section(array $a, int $level, callable $markdown): string
    {
        $level = max(1, min(6, $level));
        $html = '';
        if ($a['title'] !== '') {
            $html .= sprintf('<h%d>%s</h%d>', $level, htmlspecialchars($a['title'], ENT_QUOTES, 'UTF-8'), $level);
        }
        if (trim($a['content']) !== '') {
            $body = (string) $markdown($a['content']);
            $html .= ($html !== '' ? "\n" : '')
                . Renderer::shiftHeadings($body, min(6, $a['title'] !== '' ? $level + 1 : $level));
        }

        return $html;
    }
}
