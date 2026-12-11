<?php
namespace Grav\Plugin\Rechtstexte;

/**
 * Eigener Client fuer die eRecht24-Rechtstexte-API v2 (docs: OpenAPI-Datei der API).
 *
 * Kein SDK: Das offizielle SDK ist proprietaer lizenziert, sein Host ist eine Konstante (kein Mock moeglich), und
 * Netzfehler (HTTP-Code 0) gelten dort als Erfolg. Hier wirft jeder Fehler eine ApiException:
 * Netz/Timeout (status 0), jeder HTTP-Status >= 400, und eine Antwort ohne JSON, wo JSON erwartet wird.
 */
final class Client
{
    public const TEXT_TYPES = ['imprint', 'privacyPolicy', 'privacyPolicySocialMedia'];
    public const PUSH_TYPES = ['ping', 'message', 'imprint', 'privacyPolicy', 'privacyPolicySocialMedia'];

    public function __construct(
        private string $baseUrl,
        private string $apiKey,
        private string $pluginKey,
        private int $timeout = 10
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    /** @return array{html_de?:string,html_en?:string,created?:string,modified?:string,pushed?:string,warnings?:string} */
    public function text(string $type): array
    {
        if (!in_array($type, self::TEXT_TYPES, true)) {
            throw new \InvalidArgumentException('Unbekannter Texttyp: ' . $type);
        }

        return $this->request('GET', '/' . $type) ?? [];
    }

    /** Nachricht fuer den Admin oder null (204, keine Nachricht). */
    public function message(): ?array
    {
        return $this->request('GET', '/message');
    }

    /** @return list<array<string,mixed>> */
    public function clients(): array
    {
        return $this->request('GET', '/clients') ?? [];
    }

    /** @return array{client_id:int,secret:string} */
    public function createClient(array $data): array
    {
        return $this->request('POST', '/clients', $data) ?? [];
    }

    /** @return array{secret:string} */
    public function updateClient(int $id, array $data): array
    {
        return $this->request('PUT', '/clients/' . $id, $data) ?? [];
    }

    public function deleteClient(int $id): void
    {
        $this->request('DELETE', '/clients/' . $id);
    }

    /** @param list<string> $types */
    public function testPush(int $id, array $types): void
    {
        // Spezifikation: type ist ein Array mit explode=true, also type=a&type=b
        $query = implode('&', array_map(static fn ($t) => 'type=' . rawurlencode($t), $types));
        $this->request('POST', '/clients/' . $id . '/testPush?' . $query);
    }

    private function request(string $method, string $path, ?array $body = null): ?array
    {
        if ($this->apiKey === '' || $this->pluginKey === '') {
            throw new ApiException('API-Schlüssel und/oder Plugin-Schlüssel fehlt (Config oder Umgebungsvariable).');
        }

        $headers = [
            'Accept: application/json',
            'eRecht24-api-key: ' . $this->apiKey,
            'eRecht24-plugin-key: ' . $this->pluginKey,
            'User-Agent: Grav-Rechtstexte/0.1',
        ];
        $ch = curl_init($this->baseUrl . $path);
        $opts = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => min(5, $this->timeout),
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ];
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $headers[] = 'Content-Type: application/json';
        } elseif ($method === 'POST') {
            $opts[CURLOPT_POSTFIELDS] = '';
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $opts);

        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        curl_close($ch);

        if ($raw === false || $errno !== 0) {
            $kind = $errno === CURLE_OPERATION_TIMEDOUT ? 'Zeitüberschreitung nach ' . $this->timeout . ' s' : 'Netzwerkfehler';
            throw new ApiException($kind . ' (' . $method . ' ' . $path . '): ' . $error, 0);
        }

        $data = $raw === '' ? null : json_decode($raw, true);

        if ($status >= 400 || $status < 200) {
            $msg = is_array($data) ? (string) ($data['message_de'] ?? $data['message'] ?? '') : '';
            throw new ApiException(
                ($msg !== '' ? $msg : 'Unerwartete Antwort') . ' (HTTP ' . $status . ', ' . $method . ' ' . $path . ')',
                $status,
                is_array($data) && isset($data['error_code']) ? (int) $data['error_code'] : null,
                is_array($data) && isset($data['faq_link']) ? (string) $data['faq_link'] : null
            );
        }
        if ($status === 204) {
            return null;
        }
        if (!is_array($data)) {
            throw new ApiException('Antwort ist kein JSON (HTTP ' . $status . ', ' . $method . ' ' . $path . ')', $status);
        }

        return $data;
    }
}
