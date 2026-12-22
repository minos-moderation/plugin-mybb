<?php

declare(strict_types=1);

namespace Minos\MyBB\Tests\Plugin;

use Minos\MyBB\Gateway;
use Minos\MyBB\Settings;
use Minos\MyBB\Status;
use Minos\MyBB\Tests\Support\PluginTestCase;
use Minos\MyBB\Tests\Support\RecordingTransport;

/**
 * Shared rule F11: the gateway's key-store `503`s are transient. The key stays configured,
 * the post waits, and the administrator sees the code and that the plugin waits. The whole
 * path over HTTP against the mock gateway: `EndToEndTest`.
 */
final class KeyStoreTest extends PluginTestCase
{
    /**
     * @dataProvider keyStoreRefusals
     */
    public function testTheKeyStaysAndTheLogShowsTheCodeAndTheWait(string $code, int $waitS): void
    {
        $this->forum->plugin(new RecordingTransport([RecordingTransport::refused(503, $code, $waitS),
            RecordingTransport::accepted()]));
        $key = (new Settings($this->forum->platform()->settings()))->apiKey();
        $pid = $this->heldReply('Czeka na magazyn kluczy.');

        self::assertSame($key, (new Settings($this->forum->platform()->settings()))->apiKey(), 'the key stays configured');
        self::assertSame([Status::RETRY, TIME_NOW + $waitS],
            [$this->forum->row($pid)['status'], (int)$this->forum->row($pid)['retry_at']]);
        self::assertSame([['retry', $code]], array_map(static function (array $entry): array {
            return [$entry['event'], $entry['code']];
        }, $this->logEntries()), 'a retry, never a configuration error');
        self::assertNull($this->forum->plugin->admin->notice(TIME_NOW), 'no notice asks to check the key');
        $page = $this->forum->plugin->admin->page(TIME_NOW);
        foreach (['Ponowienie wysyłki', 'Czeka na ponowną wysyłkę', $code] as $shown) {
            self::assertStringContainsString($shown, $page);
        }
        self::assertStringNotContainsString('Błąd konfiguracji', $page);

        $this->forum->plugin->task->run(TIME_NOW + $waitS);

        self::assertCount(2, $this->forum->transport->requests);
        $sent = Gateway::KEY_HEADER . ': ' . $key;
        foreach ($this->forum->transport->requests as $request) {
            self::assertContains($sent, $request['headers'], 'the same key');
        }
        self::assertSame(Status::PENDING, $this->forum->row($pid)['status']);
    }

    /** Rule F5c applies as for any `503`: a wait past the post's time-out, the failure mode at once. */
    public function testAWaitPastTheTimeoutGivesTheFailureModeAtOnce(): void
    {
        $this->forum->plugin(new RecordingTransport([
            RecordingTransport::refused(503, 'magazyn_kluczy_nieuzgodniony', 20 * 60 + 1)]));
        $pid = $this->heldReply('Za długo.');

        self::assertSame([Status::HELD, Status::REASON_GATEWAY_LIMIT],
            [$this->forum->row($pid)['status'], $this->forum->row($pid)['verdict']]);
        self::assertNull($this->forum->platform()->lastLog(['config_error']));
    }

    /** @return array<string,array{0:string,1:int}> */
    public function keyStoreRefusals(): array
    {
        return [
            'the key is being restored'       => ['klucz_odtwarzany', 300],
            'the key store is not reconciled' => ['magazyn_kluczy_nieuzgodniony', 300],
            'the key store is unavailable'    => ['magazyn_niedostepny', 30],
        ];
    }
}
