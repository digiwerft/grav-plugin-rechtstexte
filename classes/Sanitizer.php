<?php
namespace Grav\Plugin\Rechtstexte;

/**
 * Saeubert das HTML der API vor dem Speichern (WordPress tut das mit wp_kses_post).
 *
 * Entfernt: aktive Elemente (script, style, iframe u. a.), alle on*-Attribute, javascript:/vbscript:-URLs und
 * data:-URLs in Link-Zielen, style-Attribute mit expression()/url(javascript:). Alles andere bleibt, wie eRecht24 es
 * liefert. Entities werden dabei zu UTF-8-Zeichen (&shy; -> U+00AD), die Darstellung bleibt gleich.
 */
final class Sanitizer
{
    private const REMOVE_ELEMENTS = [
        'script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet',
        'base', 'meta', 'link', 'noscript', 'template', 'svg', 'math',
    ];
    private const URL_ATTRS = ['href', 'src', 'action', 'formaction', 'xlink:href', 'data', 'poster', 'background', 'cite'];
    private const LINK_ATTRS = ['href', 'action', 'formaction', 'xlink:href'];

    public static function clean(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }

        $doc = new \DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML(
            '<?xml encoding="UTF-8"?><html><body><div id="__rechtstexte_root">' . $html . '</div></body></html>',
            LIBXML_NONET | LIBXML_HTML_NODEFDTD
        );
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        $root = $doc->getElementById('__rechtstexte_root');
        if ($root === null) {
            return '';
        }

        foreach (self::REMOVE_ELEMENTS as $tag) {
            foreach (iterator_to_array($doc->getElementsByTagName($tag)) as $node) {
                $node->parentNode?->removeChild($node);
            }
        }

        $xpath = new \DOMXPath($doc);
        foreach (iterator_to_array($xpath->query('.//@*', $root)) as $attr) {
            /** @var \DOMAttr $attr */
            $name = strtolower($attr->nodeName);
            $value = preg_replace('/[\x00-\x20]+/', '', html_entity_decode($attr->value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $drop = str_starts_with($name, 'on')
                || (in_array($name, self::URL_ATTRS, true) && preg_match('/^(javascript|vbscript|livescript):/i', $value))
                || (in_array($name, self::LINK_ATTRS, true) && preg_match('/^data:/i', $value))
                || ($name === 'style' && preg_match('/expression\(|javascript:|behaviou?r:|-moz-binding/i', $value))
                || in_array($name, ['srcdoc', 'formaction'], true);
            if ($drop) {
                $attr->ownerElement?->removeAttributeNode($attr);
            }
        }

        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= $doc->saveHTML($child);
        }

        return trim($out);
    }
}
