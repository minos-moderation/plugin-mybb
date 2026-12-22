<?php

declare(strict_types=1);

namespace Minos\MyBB;

/**
 * The gateway over HTTP. `POST {gateway}/api/v1/b2b/oceny`: sends a batch and reads the answer into one of three
 * outcomes the plugin acts on (`docs/contract.md` in `minos-moderation/client-php`):
 *
 * - {@see ACCEPTED}: `202` only, the contract's acceptance — of the items its `przyjete`
 *   names, and of no other ({@see Submitter} sends an item it leaves out again). An attempt
 *   is promised, not a verdict;
 * - {@see RETRY}: `429`, `503` (and any other 5xx), `408`, no answer at all — a timeout is
 *   a network failure — and any `2xx` other than `202`, whatever its body says: a `200`
 *   from something in front of the gateway (a hosting page, a proxy, a wrong address)
 *   accepted nothing, and may answer differently next time (shared rule F5a in
 *   client-php's `docs/plugin-behaviour.md`). The items stay pending and go again after
 *   `blad.ponow_za_s`, or after a backoff, and the whole forum pauses its sending;
 * - {@see CONFIG_ERROR}: any other answer — a `4xx` but `408` and `429`, and a redirect,
 *   with the gateway's code or `http_<status>`. Retrying will not help; the administrator
 *   must see it.
 *
 * And {@see tell} for the two routes of the shared rules R1–R7: a report of a wrong verdict
 * and a withdrawal of the consent. What their answers mean is {@see ReportSender}'s.
 *
 * What goes on the wire is the batch the caller built and the key header — the item ids
 * are `mybb:<pid>`, and no e-mail, IP address or user id is ever in an item
 * ({@see Submitter::item}). The key is never part of a result, a log or an exception.
 * No PHP 8 syntax.
 */
final class Gateway
{
    /** The route (a wire path — never renamed). */
    public const PATH = '/api/v1/b2b/oceny';

    /** The route of a report of a wrong verdict. */
    public const REPORT_PATH = '/api/v1/b2b/zgloszenia';

    /** The route of a withdrawal of the consent. */
    public const WITHDRAWAL_PATH = '/api/v1/b2b/zgloszenia/wycofanie';

    /** The key header (a wire label — never renamed). */
    public const KEY_HEADER = 'X-Gateway-Key';

    /** Seconds one request may take, connection included. */
    public const TIMEOUT_S = 10;

    /** Items one request may carry (the gateway's ceiling). */
    public const MAX_ITEMS = 20;

    public const ACCEPTED = 'accepted';
    public const RETRY = 'retry';
    public const CONFIG_ERROR = 'config_error';

    /** @var callable(string, array<int,string>, string, int): array{status:int,body:string} */
    private $transport;

    /**
     * @param callable|null $transport `fn(string $url, array $headers, string $body,
     *     int $timeoutS): array{status:int,body:string}` — status 0 when there was no
     *     answer. cURL ({@see curl}) by default; the tests pass their own.
     */
    public function __construct(?callable $transport = null)
    {
        $this->transport = $transport ?? [self::class, 'curl'];
    }

    /**
     * Sends one batch.
     *
     * @param string                          $baseUrl The gateway's address (checked by {@see Settings}).
     * @param string                          $key     The B2B key.
     * @param array<int,array<string,mixed>>  $items   1–{@see MAX_ITEMS} items.
     * @return array{outcome:string,status:int,kod:string,ponow_za_s:?int,element:?int,przyjete:array<int,string>}
     *     `kod` is the gateway's error code, or `http_<status>`, or `siec` for no answer;
     *     '' when accepted. `przyjete`: the item ids a `202` accepted (none otherwise).
     */
    public function submit(string $baseUrl, string $key, array $items): array
    {
        $body = json_encode(['elementy' => array_values($items)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($body === false) {
            // Text is made valid UTF-8 before it gets here, so this is a bug, not the network.
            return self::result(self::CONFIG_ERROR, 0, 'bledne_kodowanie', null, null, []);
        }
        $answer = $this->post($baseUrl . self::PATH, $key, $body);
        return self::classify($answer['status'], $answer['body']);
    }

    /**
     * One request to a report route.
     *
     * @param string              $baseUrl The gateway's address.
     * @param string              $path    {@see REPORT_PATH} or {@see WITHDRAWAL_PATH}.
     * @param string              $key     The B2B key.
     * @param array<string,mixed> $request The request's body.
     * @return array{status:int,data:array<int|string,mixed>,kod:string,ponow_za_s:?int} The
     *     status (0 for no answer), the decoded body, the gateway's error code, `http_<status>`
     *     or `siec`, and its `ponow_za_s`.
     */
    public function tell(string $baseUrl, string $path, string $key, array $request): array
    {
        $body = json_encode($request, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($body === false) {
            return ['status' => 0, 'data' => [], 'kod' => 'bledne_kodowanie', 'ponow_za_s' => null];
        }
        $answer = $this->post($baseUrl . $path, $key, $body);
        $data = json_decode($answer['body'], true);
        $error = self::error($answer['status'], $data);
        return ['status' => $answer['status'], 'data' => is_array($data) ? $data : [], 'kod' => $error['kod'],
            'ponow_za_s' => $error['ponow_za_s']];
    }

    /**
     * @return array{status:int,body:string}
     */
    private function post(string $url, string $key, string $body): array
    {
        $answer = call_user_func($this->transport, $url, [
            'Content-Type: application/json; charset=utf-8',
            'Accept: application/json',
            self::KEY_HEADER . ': ' . $key,
        ], $body, self::TIMEOUT_S);
        return ['status' => (int)($answer['status'] ?? 0), 'body' => (string)($answer['body'] ?? '')];
    }

    /**
     * What a refusal's body says (`{"blad": {…}}`), read so that nothing unknown passes.
     *
     * @param int   $status  The HTTP status; 0 for no answer.
     * @param mixed $decoded The decoded body.
     * @return array{kod:string,ponow_za_s:?int,element:?int}
     */
    private static function error(int $status, $decoded): array
    {
        $error = is_array($decoded) && is_array($decoded['blad'] ?? null) ? $decoded['blad'] : [];
        return [
            'kod'        => is_string($error['kod'] ?? null) && preg_match('/^[a-z0-9_]{1,40}\z/', $error['kod'])
                ? $error['kod'] : ($status === 0 ? 'siec' : 'http_' . $status),
            'ponow_za_s' => is_int($error['ponow_za_s'] ?? null) && $error['ponow_za_s'] >= 0 ? $error['ponow_za_s'] : null,
            'element'    => is_int($error['element'] ?? null) && $error['element'] >= 0 ? $error['element'] : null,
        ];
    }

    /**
     * Reads an answer into an outcome.
     *
     * @param int    $status The HTTP status; 0 for no answer.
     * @param string $body   The answer's body.
     * @return array{outcome:string,status:int,kod:string,ponow_za_s:?int,element:?int,przyjete:array<int,string>}
     */
    public static function classify(int $status, string $body): array
    {
        $decoded = json_decode($body, true);
        if ($status === 202) {
            $accepted = is_array($decoded) && is_array($decoded['przyjete'] ?? null)
                ? array_values(array_filter($decoded['przyjete'], 'is_string')) : [];
            return self::result(self::ACCEPTED, $status, '', null, null, $accepted);
        }
        if ($status >= 200 && $status < 300) {
            // Not the gateway's acceptance, whatever the body says (even a `przyjete` naming
            // every item): something else answered at its address. Retried, as no answer is.
            return self::result(self::RETRY, $status, 'http_' . $status, null, null, []);
        }
        $error = self::error($status, $decoded);
        if ($status === 0 || $status === 408 || $status === 429 || $status >= 500) {
            return self::result(self::RETRY, $status, $error['kod'], $error['ponow_za_s'], null, []);
        }
        return self::result(self::CONFIG_ERROR, $status, $error['kod'], null, $error['element'], []);
    }

    /**
     * The default transport: one cURL `POST`, no redirects followed.
     *
     * @param string            $url      The full address.
     * @param array<int,string> $headers  Header lines.
     * @param string            $body     The JSON body.
     * @param int               $timeoutS Seconds for the whole request.
     * @return array{status:int,body:string} Status 0 when there was no answer.
     */
    public static function curl(string $url, array $headers, string $body, int $timeoutS): array
    {
        $handle = curl_init($url);
        if ($handle === false) {
            return ['status' => 0, 'body' => ''];
        }
        curl_setopt_array($handle, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => min(5, $timeoutS),
            CURLOPT_TIMEOUT        => $timeoutS,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS | CURLPROTO_HTTP,
        ]);
        $answer = curl_exec($handle);
        $status = $answer === false ? 0 : (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        if (PHP_VERSION_ID < 80000) {
            curl_close($handle); // a no-op since PHP 8.0, deprecated in 8.5
        }
        return ['status' => $status, 'body' => is_string($answer) ? $answer : ''];
    }

    /**
     * @param array<int,string> $accepted
     * @return array{outcome:string,status:int,kod:string,ponow_za_s:?int,element:?int,przyjete:array<int,string>}
     */
    private static function result(string $outcome, int $status, string $code, ?int $retryS, ?int $element,
        array $accepted): array
    {
        return [
            'outcome'    => $outcome,
            'status'     => $status,
            'kod'        => $code,
            'ponow_za_s' => $retryS,
            'element'    => $element,
            'przyjete'   => $accepted,
        ];
    }
}
