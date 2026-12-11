<?php
namespace Grav\Plugin\Rechtstexte;

/**
 * Fehler beim Gespraech mit der API. `status` ist der HTTP-Code, 0 bei Netz- oder Timeout-Fehlern.
 * Die Meldung stammt aus `message_de` bzw. `message` der API und enthaelt nie einen Schluessel
 * (das `debug`-Feld der 401-Antwort wird bewusst nicht uebernommen).
 */
final class ApiException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $status = 0,
        public readonly ?int $errorCode = null,
        public readonly ?string $faqLink = null
    ) {
        parent::__construct($message, $status);
    }
}
