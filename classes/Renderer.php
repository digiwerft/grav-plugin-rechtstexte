<?php
namespace Grav\Plugin\Rechtstexte;

use Grav\Common\Grav;
use Grav\Common\Utils;
use Parsedown;
use Psr\Log\LoggerInterface;

/**
 * Ausgabe der Kopien — gemeinsam fuer Twig-Funktion, Shortcode und Seiten-Template.
 *
 * Sprache: aktive Sprache -> html_<lang>. Fehlt der Text dort, kommt `fallback_lang`; der Container traegt dann
 * `lang="<fallback>"`, damit Screenreader und Silbentrennung die richtige Sprache nehmen.
 *
 * Ueberschriften: Die H1 der Seite kommt aus dem Seitentitel. Mit `dropTitle` faellt der Dokumenttitel des Textes weg
 * (sonst stuende "Impressum" doppelt da). Die Ebenen im Text werden relativ verschoben, sodass
 * die oberste zu `top` (Standard h2) wird. eRecht24 beginnt nicht immer bei h1 (Social-Media-Text: h3), deshalb kein
 * starres h1->h2. Tiefer als h6 geht es nicht.
 *
 * Art. 21 DSGVO: eRecht24 verlangt in `warnings`, den Abschnitt zum Widerspruchsrecht "besonders hervorzuheben, z. B.
 * durch Fettdruck", liefert ihn aber nur in Versalien. Die Absaetze unter einer Ueberschrift mit "Art. 21" bekommen
 * deshalb die Klasse `rechtstext-hervorgehoben` und ihr Inhalt ein <strong> — fett in jedem Theme, umstylbar per Klasse.
 *
 * Eigene Abschnitte (`additions`, siehe Additions): nach der Art.-21-Hervorhebung, vor dropTitle und der Verschiebung
 * der Ebenen eingefuegt, also auf der Struktur, die eRecht24 liefert (h1 = Dokumenttitel). Die Kopie bleibt unberuehrt.
 *
 * Nachladen: Jede gelesene Kopie geht an Updater::note(). Ist sie faellig, holt das Plugin sie nach der Antwort.
 *
 * Rueckfall: ohne Kopie der Seiteninhalt (bzw. Shortcode-Inhalt), ohne beides ein neutraler Hinweis. Beide Faelle
 * schreiben eine Warnung ins Log.
 */
final class Renderer
{
    public function __construct(
        private Store $store,
        private Settings $settings,
        private ?LoggerInterface $log = null,
        private ?\Closure $translate = null,
        private ?\Closure $markdown = null
    ) {
        $this->markdown ??= static fn (string $md) => Sanitizer::clean(Parsedown::instance()->text($md));
    }

    public static function fromGrav(): self
    {
        $grav = Grav::instance();

        return new self(Store::fromGrav(), Settings::fromGrav(), $grav['log'] ?? null,
            static fn (string $key, string $lang) => (string) $grav['language']->translate([$key], [$lang, 'de', 'en']),
            static fn (string $md) => Sanitizer::clean((string) Utils::processMarkdown($md)));
    }

    public static function activeLang(): string
    {
        $language = Grav::instance()['language'];
        $lang = $language->enabled() ? ($language->getActive() ?: $language->getDefault()) : null;

        return is_string($lang) && $lang !== '' ? $lang : 'de';
    }

    /**
     * Text in einer Sprache, mit Rueckfall auf fallback_lang. Null, wenn es keine Kopie gibt.
     *
     * @return array{html:string, lang:string, fallback:bool}|null
     */
    public function text(string $type, ?string $lang = null, int $top = 2, bool $dropTitle = false,
        mixed $additions = []): ?array
    {
        if (!in_array($type, Client::TEXT_TYPES, true)) {
            return null;
        }
        $record = $this->store->read($type);
        Updater::note($type, $record, $this->settings->maxAge());
        if (!Store::hasCopy($record)) {
            return null;
        }
        $lang = $lang ?: self::activeLang();
        $order = array_unique([$lang, $this->settings->fallbackLang(), 'de', 'en']);
        foreach ($order as $candidate) {
            $html = (string) ($record['html_' . $candidate] ?? '');
            if (Store::hasText($html)) {
                // Art. 21 vor den Ergaenzungen hervorheben, damit eigener Text nie mit hervorgehoben wird
                $html = self::emphasizeArt21($html);
                if ($additions) {
                    $res = Additions::apply($html, $additions, $this->markdown);
                    $html = $res['html'];
                    foreach ($res['report'] as $r) {
                        if ($r['status'] === Additions::MISSING) {
                            $this->log?->warning(sprintf('rechtstexte: Abschnitt „%s“ in %s/%s nicht gefunden, Ergänzung steht am Ende',
                                $r['section'], $type, $candidate));
                        }
                    }
                }
                if ($dropTitle) {
                    $html = self::dropTitle($html);
                }

                return ['html' => self::shiftHeadings($html, $top), 'lang' => $candidate, 'fallback' => $candidate !== $lang];
            }
        }

        return null;
    }

    /** HTML des Textes im Container oder null — fuer die Twig-Funktion `rechtstext()`. */
    public function html(string $type, ?string $lang = null, int $top = 2, bool $dropTitle = false,
        mixed $additions = []): ?string
    {
        $lang = $lang ?: self::activeLang();
        $text = $this->text($type, $lang, $top, $dropTitle, $additions);

        return $text === null ? null : self::wrap($type, $text['html'], $text['fallback'] ? $text['lang'] : null);
    }

    /**
     * Vollstaendige Ausgabe fuer Seite und Shortcode: Text, sonst `$fallback` (Seiten-/Shortcode-Inhalt), sonst Hinweis.
     */
    public function render(string $type, ?string $fallback = null, ?string $lang = null, int $top = 2, string $where = '',
        bool $dropTitle = false, mixed $additions = []): string
    {
        $lang = $lang ?: self::activeLang();
        $html = $this->html($type, $lang, $top, $dropTitle, $additions);
        if ($html !== null) {
            return $html;
        }

        $where = $where !== '' ? ' (' . $where . ')' : '';
        if ($fallback !== null && Store::hasText($fallback)) {
            $this->log?->warning(sprintf('rechtstexte: keine Kopie für %s/%s%s, zeige den Seiteninhalt', $type, $lang, $where));

            return self::wrap($type, $fallback, null, 'rechtstext--seiteninhalt');
        }

        $this->log?->warning(sprintf('rechtstexte: weder Kopie noch Seiteninhalt für %s/%s%s, zeige Hinweis', $type, $lang, $where));
        $notice = $this->translate ? ($this->translate)('PLUGIN_RECHTSTEXTE.NO_TEXT', $lang) : '';
        if ($notice === '' || $notice === 'PLUGIN_RECHTSTEXTE.NO_TEXT') {
            $notice = $lang === 'de' ? 'Dieser Rechtstext ist vorübergehend nicht verfügbar.' : 'This legal text is temporarily unavailable.';
        }

        return self::wrap($type, '<p class="rechtstext-hinweis">' . htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') . '</p>',
            null, 'rechtstext--hinweis');
    }

    /**
     * Entfernt den Dokumenttitel ("Impressum", "Datenschutzerklaerung"), wenn die Seite ihn schon als H1 traegt:
     * die erste Ueberschrift, sofern sie am Anfang steht und als einzige die oberste Ebene hat. Texte ohne eigenen
     * Titel (Social Media beginnt mit mehreren h3) bleiben unveraendert.
     */
    public static function dropTitle(string $html): string
    {
        if (!preg_match('#^\s*<h([1-6])\b[^>]*>.*?</h\1>\s*#is', $html, $first) || !preg_match_all('#<h([1-6])\b#i', $html, $m)) {
            return $html;
        }
        $levels = array_map('intval', $m[1]);
        $top = min($levels);
        if ((int) $first[1] !== $top || count(array_keys($levels, $top, true)) !== 1) {
            return $html;
        }

        return substr($html, strlen($first[0]));
    }

    /** Hebt bzw. senkt alle Ueberschriften so, dass die oberste Ebene `top` ist (2..6). */
    public static function shiftHeadings(string $html, int $top = 2): string
    {
        $top = max(1, min(6, $top));
        if (!preg_match_all('#<h([1-6])\b#i', $html, $m)) {
            return $html;
        }
        $shift = $top - min(array_map('intval', $m[1]));
        if ($shift === 0) {
            return $html;
        }

        return preg_replace_callback('#<(/?)h([1-6])\b#i', static function ($x) use ($shift) {
            return '<' . $x[1] . 'h' . max(1, min(6, (int) $x[2] + $shift));
        }, $html);
    }

    /**
     * Inhaltsverzeichnis: gibt jeder Ueberschrift der Ebene `level` eine ID (Sprungziel) und liefert sie als Liste.
     * Fuer fertig gerendertes HTML (nach shiftHeadings), das Layout ist Sache des Themes. Vorhandene IDs bleiben,
     * neue entstehen aus dem Text ohne Nummerierung ("3. Allgemeine Hinweise" -> prefix + "allgemeine-hinweise"),
     * doppelte bekommen -2, -3 …
     *
     * @return array{html:string, items:list<array{id:string, label:string}>}
     */
    public static function toc(string $html, int $level = 2, string $prefix = ''): array
    {
        $level = max(1, min(6, $level));
        $items = [];
        $used = [];
        $html = preg_replace_callback('#<h' . $level . '\b([^>]*)>(.*?)</h' . $level . '>#is',
            static function ($m) use (&$items, &$used, $level, $prefix) {
                $label = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($m[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
                if ($label === '') {
                    return $m[0];
                }
                if (preg_match('#\sid\s*=\s*"([^"]+)"#i', $m[1], $existing)) {
                    $id = html_entity_decode($existing[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    $attrs = $m[1];
                } else {
                    $base = $prefix . self::slug($label);
                    $id = $base;
                    for ($n = 2; isset($used[$id]); $n++) {
                        $id = $base . '-' . $n;
                    }
                    $attrs = ' id="' . htmlspecialchars($id, ENT_QUOTES, 'UTF-8') . '"' . $m[1];
                }
                $used[$id] = true;
                $items[] = ['id' => $id, 'label' => $label];

                return '<h' . $level . $attrs . '>' . $m[2] . '</h' . $level . '>';
            }, $html) ?? $html;

        return ['html' => $html, 'items' => $items];
    }

    /** Slug fuer Sprungziele: ohne Nummerierung, Trennstriche und weiche Trennungen, nur a-z0-9 und Bindestrich. */
    public static function slug(string $label): string
    {
        $s = str_replace(["\u{00AD}", "\u{200B}"], '', $label);
        $s = preg_replace('/^\s*[0-9]+(\.[0-9]+)*\.?\s+/u', '', $s);
        $s = strtr(mb_strtolower($s, 'UTF-8'), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'é' => 'e', 'è' => 'e', 'à' => 'a']);
        $s = trim(preg_replace('/[^a-z0-9]+/', '-', $s), '-');

        return $s !== '' ? $s : 'abschnitt';
    }

    /** Absaetze zwischen einer Ueberschrift mit "Art. 21" und der naechsten Ueberschrift fett und mit Klasse. */
    public static function emphasizeArt21(string $html): string
    {
        return preg_replace_callback(
            '#(<h([1-6])\b[^>]*>(?:(?!</h\2>).)*?Art\.\s*21\b(?:(?!</h\2>).)*</h\2>)(.*?)(?=<h[1-6]\b|$)#is',
            static fn ($m) => $m[1] . preg_replace_callback(
                '#<p\b([^>]*)>(.*?)</p>#is',
                static fn ($p) => str_contains($p[1], 'rechtstext-hervorgehoben') ? $p[0]
                    : '<p class="rechtstext-hervorgehoben"' . preg_replace('#\sclass="[^"]*"#i', '', $p[1]) . '><strong>' . $p[2] . '</strong></p>',
                $m[3]
            ),
            $html
        ) ?? $html;
    }

    private static function wrap(string $type, string $inner, ?string $lang, string $extraClass = ''): string
    {
        return sprintf('<div class="rechtstext rechtstext--%s%s"%s>%s</div>',
            htmlspecialchars($type, ENT_QUOTES, 'UTF-8'),
            $extraClass !== '' ? ' ' . $extraClass : '',
            $lang !== null ? ' lang="' . htmlspecialchars($lang, ENT_QUOTES, 'UTF-8') . '"' : '',
            "\n" . $inner . "\n");
    }
}
