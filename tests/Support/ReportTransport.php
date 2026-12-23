<?php

declare(strict_types=1);

namespace Minos\MyBB\Tests\Support;

use Minos\MyBB\Gateway;

/**
 * A gateway transport for the report routes (shared rules R1–R7): it records each request and
 * answers from a script, else as the gateway does when all is well — a report counted, its text
 * relayed, a withdrawal carried out, a post accepted. {@see $during} runs while a request is on
 * its way: another process of the forum acting in the meantime.
 */
final class ReportTransport
{
    /** @var array<int,array{url:string,path:string,body:array<string,mixed>,key:string,timeout:int}> */
    public $requests = [];

    /** @var array<int,array{status:int,body:string}|\Throwable> The next answers to reports, in order. */
    public $reports = [];

    /** @var array<int,array{status:int,body:string}|\Throwable> The next answers to withdrawals, in order. */
    public $withdrawals = [];

    /** @var array<int,array{status:int,body:string}|\Throwable> The next answers to posts, in order. */
    public $posts = [];

    /** @var array<int,callable> Work done during the next requests, one each. */
    public $during = [];

    /** @return array{status:int,body:string} */
    public function __invoke(string $url, array $headers, string $body, int $timeoutS): array
    {
        $path = (string)parse_url($url, PHP_URL_PATH);
        $decoded = (array)json_decode($body, true);
        $key = '';
        foreach ($headers as $header) {
            if (strpos($header, Gateway::KEY_HEADER . ': ') === 0) {
                $key = substr($header, strlen(Gateway::KEY_HEADER . ': '));
            }
        }
        $this->requests[] = ['url' => substr($url, 0, -strlen($path)), 'path' => $path, 'body' => $decoded, 'key' => $key, 'timeout' => $timeoutS];
        $during = array_shift($this->during);
        if ($during !== null) {
            $during($decoded);
        }
        if ($path === Gateway::REPORT_PATH) {
            $answer = array_shift($this->reports) ?? self::counted(isset($decoded['tekst']) ? 'przekazane' : 'bez_tresci');
        } elseif ($path === Gateway::WITHDRAWAL_PATH) {
            $answer = array_shift($this->withdrawals) ?? self::withdrawn();
        } else {
            $answer = array_shift($this->posts) ?? RecordingTransport::answerTo($body);
        }
        if ($answer instanceof \Throwable) {
            throw $answer;
        }
        return $answer;
    }

    /** @return array{status:int,body:string} The gateway's `200` to a report. */
    public static function counted(string $outcome): array
    {
        return ['status' => 200, 'body' => (string)json_encode(['zliczone' => true, 'przekazanie' => $outcome])];
    }

    /** @return array{status:int,body:string} The gateway's `200` to a withdrawal. */
    public static function withdrawn(): array
    {
        return ['status' => 200, 'body' => '{"wycofano": true}'];
    }

    /** @return array{status:int,body:string} No answer. */
    public static function silence(): array
    {
        return ['status' => 0, 'body' => ''];
    }

    /**
     * The bodies sent to one route.
     *
     * @return array<int,array<string,mixed>>
     */
    public function sentTo(string $path): array
    {
        return array_column(array_filter($this->requests, static function (array $request) use ($path): bool {
            return $request['path'] === $path;
        }), 'body');
    }
}
