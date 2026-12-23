<?php

declare(strict_types=1);

namespace Minos\MyBB\Tests\Plugin;

use Minos\MyBB\Admin;
use Minos\MyBB\Gateway;
use Minos\MyBB\Installer;
use Minos\MyBB\Platform;
use Minos\MyBB\ReportSender;
use Minos\MyBB\Settings;
use Minos\MyBB\Status;
use Minos\MyBB\Task;
use Minos\MyBB\Tests\Support\Forum;
use Minos\MyBB\Tests\Support\PageEnded;
use Minos\MyBB\Tests\Support\RecordingTransport;
use Minos\MyBB\Tests\Support\ReportTestCase;
use Minos\MyBB\Tests\Support\ReportTransport;
use Moderation;

/**
 * Shared rules R3, R6 and R7: the consent's setting, and its withdrawal — switched off, for one
 * post, before the key is replaced, before the plugin is deactivated or uninstalled.
 */
final class WithdrawalTest extends ReportTestCase
{
    private const OTHER_KEY = 'wgb2b_inny_klucz_00000000000';
    private const OTHER_GATEWAY = 'https://inna-brama.example.com';

    // ---------------------------------------------------------------- the setting (R3)

    public function testTheConsentIsOffOnAFreshInstallAfterAnUpdateAndForAnythingButOne(): void
    {
        self::assertSame('0', $this->forum->platform()->storedSetting(Settings::REPORT_CONSENT));
        // An earlier version's settings, then the update's activation.
        $this->forum->pdo->exec("DELETE FROM mybb_settings WHERE name='minos_report_consent'");
        minos_activate();
        self::assertSame('0', $this->forum->platform()->storedSetting(Settings::REPORT_CONSENT));
        $this->consent();
        minos_activate();
        self::assertSame('1', $this->forum->platform()->storedSetting(Settings::REPORT_CONSENT), 'a person\'s choice stays');

        foreach (['', '0', 'on', 'yes', ' 1'] as $value) {
            self::assertFalse((new Settings([Settings::REPORT_CONSENT => $value]))->reportConsent(), $value);
            $this->forum->pdo->exec("UPDATE mybb_settings SET value='" . $value . "' WHERE name='minos_report_consent'");
            $this->reported('Tajny ' . $value);
        }
        self::assertStringNotContainsString('Tajny', $this->stored());
    }

    public function testTheSettingSaysWhatIsSentAndWhere(): void
    {
        $setting = $this->forum->plugin->installer->settings()[Settings::REPORT_CONSENT];
        self::assertSame(['yesno', '0'], [$setting['optionscode'], $setting['value']]);
        foreach (['Domyślnie „nie”', 'TEKST POSTU', '3000 znaków', 'tytułem wątku i ankietą', 'do bramy Wergiliusza',
            'przez człowieka', 'dane osobowe', 'cofa zgodę'] as $said) {
            self::assertStringContainsString($said, $setting['description']);
        }
    }

    // ---------------------------------------------------------------- switched off (R6)

    public function testSwitchingTheConsentOffWithdrawsEverythingAndDeletesWaitingTexts(): void
    {
        $this->relayedText();
        $this->reported('Tekst, który jeszcze czeka.');
        $this->saveSettings([Settings::REPORT_CONSENT => '0']);
        self::assertSame([['wszystkie', '']], $this->open());
        self::assertStringNotContainsString('jeszcze czeka', $this->stored(), 'at once, not with the next run');

        $this->runTask(time());
        self::assertSame([['wszystkie' => true]], $this->sentWithdrawals());
        self::assertArrayNotHasKey('tekst', $this->sentReports()[1], 'the report itself goes, with labels');
        self::assertSame([[], []], [$this->open(), $this->forum->platform()->relayed()]);
        $this->runTask(time() + 86400);
        self::assertCount(1, $this->sentWithdrawals(), 'a confirmation is final');
    }

    public function testOtherSettingsWithdrawNothing(): void
    {
        $this->relayedText();
        $this->saveSettings([Settings::REPORT_CONSENT => '1', 'minos_profile' => 'forum_teen']);
        $this->saveSettings(['minos_profile' => 'forum_adult']);
        self::assertSame([], $this->open());
    }

    public function testAWithdrawalThatCannotBeStoredLeavesTheConsentOnAndSaysSo(): void
    {
        $this->relayedText();
        $this->forum->db->beforeNextWrite('INSERT INTO mybb_minos_withdrawals', static function (): void {
            throw new \RuntimeException(Moderation::SECRET_TEXT);
        });
        $this->saveSettings([Settings::REPORT_CONSENT => '0']);
        self::assertSame('1', $this->forum->platform()->storedSetting(Settings::REPORT_CONSENT));
        self::assertStringContainsString('zgoda pozostaje włączona', $this->notice());
        self::assertSame(['error', 'withdraw'], $this->events()[0]);

        $this->saveSettings([Settings::REPORT_CONSENT => '0']);
        self::assertSame('0', $this->forum->platform()->storedSetting(Settings::REPORT_CONSENT));
        self::assertSame('', $this->notice());
    }

    /**
     * @dataProvider refusalsToWaitFor
     */
    public function testAWithdrawalIsKeptUntilTheGatewayConfirmsAlsoSwitchedOff(array $answer, string $code, int $waitS): void
    {
        $this->relayedText();
        $this->saveSettings([Settings::REPORT_CONSENT => '0', 'minos_enabled' => '0']);
        $this->gateway->withdrawals = [$answer];
        $now = time();
        $this->runTask($now);
        $row = $this->forum->platform()->openWithdrawals()[0];
        self::assertSame([$code, $now + $waitS], [$row['error_code'], (int)$row['retry_at']]);
        self::assertNotSame([], $this->forum->platform()->relayed(), 'the consent still stands');
        self::assertStringContainsString('czekające na potwierdzenie bramy: 1', $this->page());
        self::assertStringContainsString($code, $this->notice(), 'told on every page, not only beside the setting');

        $this->runTask($now + $waitS - 1);
        self::assertCount(1, $this->sentWithdrawals());
        $this->runTask($now + $waitS);
        self::assertCount(2, $this->sentWithdrawals());
        self::assertSame([[], []], [$this->open(), $this->forum->platform()->relayed()]);
        self::assertStringNotContainsString('czekające na potwierdzenie', $this->page());
        self::assertSame('', $this->notice());
    }

    /** @return array<string,array{0:array{status:int,body:string},1:string,2:int}> */
    public function refusalsToWaitFor(): array
    {
        return [
            'the pool is spent'         => [RecordingTransport::refused(429, 'limit_wycofan_klucza', 90), 'limit_wycofan_klucza', 90],
            'the review did not confirm' => [RecordingTransport::refused(502, 'wycofanie_nieudane'), 'wycofanie_nieudane', 60],
            'the relay is not configured' => [RecordingTransport::refused(503, 'wycofanie_niedostepne', 300), 'wycofanie_niedostepne', 300],
            'the key store is down'     => [RecordingTransport::refused(503, 'magazyn_niedostepny', 30), 'magazyn_niedostepny', 30],
            'no answer'                 => [ReportTransport::silence(), 'siec', 60],
            'a page in its place'       => [['status' => 200, 'body' => '<html>OK</html>'], 'http_200', 60],
            'a 200 that says no'        => [['status' => 200, 'body' => '{"wycofano": false}'], 'http_200', 60],
            'a 200 that says yes in words' => [['status' => 200, 'body' => '{"wycofano": "true"}'], 'http_200', 60],
            'a refusal'                 => [RecordingTransport::refused(403, 'nie_ta_powierzchnia'), 'nie_ta_powierzchnia', 3600],
            'an unknown key'            => [RecordingTransport::refused(401, 'brak_klucza'), 'brak_klucza', 60],
        ];
    }

    public function testARefusedWithdrawalIsToldLoggedOnceAndOutlivesTheThirtyDays(): void
    {
        $this->relayedText();
        $this->saveSettings([Settings::REPORT_CONSENT => '0', 'minos_enabled' => '0']);
        $this->gateway->withdrawals = array_fill(0, 5, RecordingTransport::refused(403, 'nie_ta_powierzchnia'));
        $now = time();
        foreach ([0, 3600, 7200, 31 * 86400, 62 * 86400] as $later) {
            $this->runTask($now + $later);
        }
        self::assertCount(5, $this->sentWithdrawals());
        self::assertSame([['wszystkie', '']], $this->open());
        self::assertSame([], $this->events(), 'its log entry is older than 30 days by now');
        self::assertStringContainsString('odrzuciła wycofanie zgody na przekazywanie tekstów postów (kod: nie_ta_powierzchnia)',
            $this->notice(), 'told also while switched off');
        $this->runTask($now + 63 * 86400);
        self::assertSame([], $this->open(), 'mended: confirmed');
        self::assertSame('', $this->notice());
    }

    public function testAReasonIsLoggedWhenItChanges(): void
    {
        $this->relayedText();
        $this->saveSettings([Settings::REPORT_CONSENT => '0']);
        $refusal = RecordingTransport::refused(403, 'nie_ta_powierzchnia');
        $this->gateway->withdrawals = [ReportTransport::silence(), $refusal, $refusal];
        foreach ([0, 60, 3660, 7260] as $later) {
            $this->runTask(time() + $later);
        }
        self::assertSame([['withdraw_retry', 'siec'], ['withdraw_refused', 'nie_ta_powierzchnia'], ['withdrawn', '']], $this->events());
    }

    /** The consent went off without the settings page: a restored database, an import. */
    public function testAConsentThatWentOffWithoutTheFormIsWithdrawnByTheNextRun(): void
    {
        $this->relayedText();
        $this->reported('Tekst, który jeszcze czeka.');
        $this->forum->pdo->exec("UPDATE mybb_settings SET value='0' WHERE name='minos_report_consent'");
        $this->forum->set(['minos_enabled' => '0']);
        $this->gateway->withdrawals = [RecordingTransport::refused(502, 'wycofanie_nieudane')];
        $this->runTask(TIME_NOW + 10);
        self::assertStringNotContainsString('jeszcze czeka', $this->stored());
        self::assertSame([['wszystkie' => true]], $this->sentWithdrawals());
        $wid = $this->forum->platform()->openWithdrawals()[0]['wid'];

        $this->runTask(TIME_NOW + 20);
        self::assertSame($wid, $this->forum->platform()->openWithdrawals()[0]['wid'], 'asked for once');
        $this->runTask(TIME_NOW + 80);
        $this->runTask(TIME_NOW + 86400);
        self::assertCount(2, $this->sentWithdrawals(), 'and never again once confirmed');
    }

    public function testWithTheConsentOffNoWaitingReportKeepsAText(): void
    {
        $this->consent();
        $this->reported('Tekst, który jeszcze czeka.');
        $this->forum->pdo->exec("UPDATE mybb_settings SET value='0' WHERE name='minos_report_consent'");
        $this->forum->set(['minos_enabled' => '0']);
        $this->runTask();
        self::assertStringNotContainsString('jeszcze czeka', $this->stored(), 'nothing was relayed, and it is off');
        self::assertSame([], $this->gateway->sentTo(Gateway::WITHDRAWAL_PATH));

        $this->forum->set(['minos_enabled' => '1']);
        $this->consent();
        $this->reported('Tekst bez klucza.');
        $this->forum->set(['minos_api_key' => '']);
        $this->saveSettings([Settings::REPORT_CONSENT => '0']);
        self::assertStringNotContainsString('bez klucza', $this->stored(), 'at once, also without a key');
    }

    // ---------------------------------------------------------------- order and texts on their way

    /** The plugin is leaving: one request, whatever waits. */
    public function testTheLastChanceIsOneRequest(): void
    {
        foreach (['mybb:1', 'mybb:2'] as $item) {
            $this->forum->platform()->withdraw(ReportSender::ONE, $item, self::fingerprint(), self::GATEWAY, TIME_NOW + 600);
        }
        (new ReportSender($this->forum->platform(), new Gateway($this->gateway)))
            ->sendWithdrawals(new Settings($this->forum->mybb->settings), TIME_NOW, true);
        self::assertSame([['id' => 'mybb:1']], $this->sentWithdrawals(), 'due or not');
    }

    /** Everything goes first: neither many single withdrawals nor their refusal hold it. */
    public function testTheWithdrawalOfEverythingGoesBeforeSingleOnes(): void
    {
        $this->relayedText();
        $platform = $this->forum->platform();
        $platform->withdraw(ReportSender::ALL, '', self::fingerprint(), self::GATEWAY, TIME_NOW);
        $all = $platform->openWithdrawals()[0]['wid'];
        for ($i = 1; $i <= ReportSender::BATCH + 5; $i++) {
            $platform->withdraw(ReportSender::ONE, 'mybb:' . (1000 + $i), self::fingerprint(), self::GATEWAY, TIME_NOW);
        }
        // As a table restored in another order would have it.
        $this->forum->pdo->exec('UPDATE mybb_minos_withdrawals SET wid=99999 WHERE wid=' . $all);
        $this->gateway->withdrawals = [1 => RecordingTransport::refused(429, 'limit_wycofan_klucza', 60)];
        array_unshift($this->gateway->withdrawals, ['status' => 200, 'body' => '{"wycofano": true}']);
        $this->runTask();
        self::assertSame(['wszystkie' => true], $this->sentWithdrawals()[0]);
        self::assertCount(2, $this->sentWithdrawals(), 'and a wait asked for ends the run');
        self::assertSame([], $platform->relayed());

        $this->runTask(TIME_NOW + 60);
        self::assertCount(2 + ReportSender::BATCH, $this->sentWithdrawals(), 'at most a batch a run');
    }

    public function testAWithdrawalOfEverythingTakesThePlaceOfTheKeysOthers(): void
    {
        $platform = $this->forum->platform();
        $platform->withdraw(ReportSender::ONE, 'mybb:1', self::fingerprint(), self::GATEWAY, TIME_NOW);
        $platform->withdraw(ReportSender::ONE, 'mybb:2', self::fingerprint(self::OTHER_KEY), self::GATEWAY, TIME_NOW);
        $platform->withdraw(ReportSender::ALL, '', self::fingerprint(), self::GATEWAY, TIME_NOW);
        $platform->withdraw(ReportSender::ALL, '', self::fingerprint(), self::GATEWAY, TIME_NOW);
        self::assertSame([['id', 'mybb:2'], ['wszystkie', '']], $this->open());
    }

    /** A single withdrawal that throws stops no other (F6). */
    public function testAWithdrawalThatThrowsStopsNoOther(): void
    {
        foreach (['mybb:1', 'mybb:2'] as $item) {
            $this->forum->platform()->withdraw(ReportSender::ONE, $item, self::fingerprint(), self::GATEWAY, TIME_NOW);
        }
        $this->gateway->withdrawals = [new \RuntimeException(Moderation::SECRET_TEXT)];
        $this->runTask();
        self::assertSame([['id', 'mybb:1']], $this->open());
        self::assertSame([['error', 'withdraw'], ['withdrawn', '']], $this->events());
        $this->runTask(TIME_NOW + ReportSender::STALE_S);
        self::assertSame([], $this->open(), 'and is sent again');
    }

    public function testAWithdrawalWaitsForATextOnItsWay(): void
    {
        $this->consent();
        $this->reported('Tekst w drodze.');
        $other = $this->otherProcess();
        $settings = new Settings($this->forum->mybb->settings);
        $this->gateway->during = [function () use ($other, $settings): void {
            // The administrator switches the consent off, and another run starts.
            $this->saveSettings([Settings::REPORT_CONSENT => '0']);
            $other['sender']->run($settings, time());
        }];
        // Later than the form's own clock reads, whatever second it is saved in.
        $this->runTask(time() + 60);

        self::assertSame([], $other['gateway']->requests, 'the other run waits');
        self::assertArrayHasKey('tekst', $this->sentReports()[0], 'the guard: the text had left');
        self::assertSame([['wszystkie' => true]], $this->sentWithdrawals(), 'this run sends it, after the text');
        self::assertSame([[], []], [$this->open(), $this->forum->platform()->relayed()]);
    }

    /** Confirmed while a text it covers was on its way: asked for again after it. */
    public function testAWithdrawalConfirmedBeforeATextArrivedIsAskedForAgain(): void
    {
        $this->consent();
        $pid = $this->reported('Tekst w drodze.');
        $this->gateway->during = [function () use ($pid): void {
            foreach ([[ReportSender::ALL, ''], [ReportSender::ONE, 'mybb:' . $pid]] as [$scope, $item]) {
                $this->forum->platform()->withdraw($scope, $item, self::fingerprint(), self::GATEWAY, TIME_NOW);
            }
            $this->forum->pdo->exec("UPDATE mybb_minos_withdrawals SET status='done', handled_at=" . TIME_NOW);
        }];
        $this->runTask();
        self::assertSame([['wszystkie' => true]], array_slice($this->sentWithdrawals(), 0, 1));
        self::assertSame([], $this->forum->platform()->relayed());
    }

    /** The same, queued long before the text left: its confirmation came while the text was on its way. */
    public function testAnOldWithdrawalConfirmedBeforeATextArrivedIsAskedForAgain(): void
    {
        $this->consent();
        $this->reported('Tekst w drodze.');
        $this->gateway->during = [function (): void {
            $this->forum->platform()->withdraw(ReportSender::ALL, '', self::fingerprint(), self::GATEWAY, TIME_NOW - 600);
            $this->forum->pdo->exec("UPDATE mybb_minos_withdrawals SET status='done', handled_at=" . TIME_NOW);
        }];
        $this->runTask();
        self::assertSame([['wszystkie' => true]], $this->sentWithdrawals());
    }

    /**
     * A deactivation asks while a text is on its way, and the text is answered before the
     * withdrawal is: which came first at the review nobody knows, so it is asked for again.
     *
     * @dataProvider textsAnsweredMeanwhile
     */
    public function testATextAnsweredWhileTheWithdrawalWaitsKeepsItOpen(bool $startedBefore): void
    {
        $this->relayedText('Wcześniejszy tekst.');
        $this->reported('Tekst w drodze.');
        $rid = (int)$this->reports()[1]['rid'];
        $now = time();
        $starts = function () use ($rid, $now): void {
            $this->forum->platform()->markRelayed(self::fingerprint(), self::GATEWAY, $rid, $now);
            $this->forum->pdo->exec("UPDATE mybb_minos_reports SET status='sending', text_out=1, started_at=" . $now . ' WHERE rid=' . $rid);
        };
        if ($startedBefore) {
            $starts();
        }
        $other = $this->otherProcess();
        $other['gateway']->during = [function () use ($rid, $starts, $startedBefore): void {
            if (!$startedBefore) {
                $starts();
            }
            $this->forum->pdo->exec("UPDATE mybb_minos_reports SET status='sent', text_out=0 WHERE rid=" . $rid);
        }];
        $GLOBALS['message'] = '';
        $other['installer']->deactivate($now);
        self::assertCount(1, $other['gateway']->requests, 'the guard: it was confirmed');
        self::assertSame([['wszystkie', '']], $this->open());
        self::assertNotSame([], $this->forum->platform()->relayed());
        self::assertStringContainsString('UWAGA', $GLOBALS['message']);
    }

    /** @return array<string,array{0:bool}> */
    public function textsAnsweredMeanwhile(): array
    {
        return ['it left before the withdrawal' => [true], 'it left after the withdrawal' => [false]];
    }

    /** Asked for again while its request was on its way: that answer is not the new one's. */
    public function testAnAnswerSaysNothingAboutAWithdrawalAskedForSince(): void
    {
        $this->relayedText();
        $this->forum->platform()->withdraw(ReportSender::ALL, '', self::fingerprint(), self::GATEWAY, TIME_NOW);
        $this->gateway->during = [function (): void {
            $this->forum->platform()->withdraw(ReportSender::ALL, '', self::fingerprint(), self::GATEWAY, TIME_NOW + 600);
        }];
        $this->runTask();
        self::assertSame([['wszystkie', '']], $this->open());
    }

    public function testTwoRunsDoNotBothSendAWithdrawal(): void
    {
        $this->forum->platform()->withdraw(ReportSender::ALL, '', self::fingerprint(), self::GATEWAY, TIME_NOW);
        $other = $this->otherProcess();
        $this->gateway->during = [function () use ($other): void {
            $other['sender']->run(new Settings($this->forum->mybb->settings), TIME_NOW);
        }];
        $this->runTask();
        self::assertSame([1, 0], [count($this->sentWithdrawals()), count($other['gateway']->requests)]);
    }

    // ---------------------------------------------------------------- one post (R6, `id`)

    public function testThePagesButtonWithdrawsOneReportsText(): void
    {
        $pid = $this->relayedText('Tekst u recenzentów.');
        $this->relayedText('Drugi tekst u recenzentów.');
        $this->forum->mybb->post_code = 'atrapa"tokenu';
        $rid = (int)$this->reports()[0]['rid'];
        $page = $this->page();
        self::assertStringContainsString('name="' . Admin::WITHDRAW . '" value="' . $rid . '"', $page);
        self::assertStringContainsString('name="my_post_key" value="atrapa&quot;tokenu"', $page);
        self::assertStringNotContainsString('u recenzentów.', $page, 'never a text');

        $this->forum->mybb->input = [Admin::WITHDRAW => (string)$rid];
        $this->loadPage();
        self::assertSame([], $this->open(), 'a GET, or a POST without MyBB\'s token, withdraws nothing');
        $this->forum->mybb->request_method = 'post';
        $page = $this->loadPage();
        self::assertSame([['id', 'mybb:' . $pid]], $this->open());
        self::assertSame('success', $this->forum->page->extra_messages[0]['type']);
        self::assertStringNotContainsString('name="' . Admin::WITHDRAW . '" value="' . $rid . '"', $page);
        $this->loadPage();
        self::assertCount(1, $this->open(), 'asked for once');

        $this->runTask(time());
        self::assertSame([['id' => 'mybb:' . $pid]], $this->sentWithdrawals());
        self::assertNotSame([], $this->forum->platform()->relayed(), 'the other text is still there');
    }

    public function testAButtonThatCannotStoreTheWithdrawalSaysSoAndStays(): void
    {
        $this->relayedText();
        $this->forum->db->beforeNextWrite('INSERT INTO mybb_minos_withdrawals', static function (): void {
            throw new \RuntimeException(Moderation::SECRET_TEXT);
        });
        $this->forum->mybb->input = [Admin::WITHDRAW => (string)$this->reports()[0]['rid']];
        $this->forum->mybb->request_method = 'post';
        $page = $this->loadPage();
        self::assertStringContainsString('Nie udało się zapisać wycofania', $this->forum->page->extra_messages[0]['message']);
        self::assertStringContainsString('name="' . Admin::WITHDRAW . '"', $page);
    }

    // ---------------------------------------------------------------- the key (R7)

    public function testTheKeyIsNotReplacedOrClearedUntilItsTextsAreWithdrawn(): void
    {
        $this->relayedText();
        $this->saveSettings(['minos_profile' => 'forum_teen'], ['minos_api_key' => self::OTHER_KEY]);
        self::assertSame([Forum::KEY, 'forum_teen'], [$this->forum->mybb->settings['minos_api_key'], $this->forum->mybb->settings['minos_profile']],
            'the rest is saved');
        self::assertStringContainsString('Nie zmieniono klucza API', $this->notice());
        $this->saveSettings([], [], ['minos_api_key' => '1']);
        self::assertSame(Forum::KEY, $this->forum->mybb->settings['minos_api_key']);
        $this->saveSettings([], ['minos_api_key' => Forum::KEY]);
        self::assertSame('', $this->notice(), 'the same key is no change');

        $this->saveSettings([Settings::REPORT_CONSENT => '0'], ['minos_api_key' => self::OTHER_KEY]);
        self::assertSame(Forum::KEY, $this->forum->mybb->settings['minos_api_key'], 'asked for is not confirmed');
        $this->runTask(time());
        self::assertSame('', $this->notice(), 'withdrawn: nothing keeps the key');
        $this->saveSettings([], ['minos_api_key' => self::OTHER_KEY]);
        self::assertSame(self::OTHER_KEY, $this->forum->mybb->settings['minos_api_key']);
    }

    public function testTheWebhookSecretIsNeverKeptBack(): void
    {
        $this->relayedText();
        $this->saveSettings([], ['minos_webhook_secret' => 'inny-sekret-webhooka-0123456789']);
        self::assertSame('inny-sekret-webhooka-0123456789', $this->forum->mybb->settings['minos_webhook_secret']);
    }

    /** A revoked key relayed nothing, or cannot withdraw it: it never locks its own field. */
    public function testARevokedKeyMayBeReplaced(): void
    {
        $this->consent();
        $this->reported();
        $this->gateway->reports = [RecordingTransport::refused(401, 'brak_klucza')];
        $this->runTask();
        self::assertSame([], $this->forum->platform()->relayed(), 'the refused report relayed nothing');
        $this->saveSettings([], ['minos_api_key' => self::OTHER_KEY]);
        self::assertSame(self::OTHER_KEY, $this->forum->mybb->settings['minos_api_key']);
    }

    public function testAKeyTheGatewayNoLongerKnowsMayBeReplacedUnlessATextLeftSince(): void
    {
        $this->relayedText();
        $this->saveSettings([Settings::REPORT_CONSENT => '0']);
        $this->gateway->withdrawals = [['status' => 401, 'body' => 'proxy'], RecordingTransport::refused(401, 'brak_klucza')];
        $now = time();
        $this->runTask($now);
        self::assertTrue(ReportSender::keyIsLocked($this->forum->platform(), self::fingerprint()), 'a 401 that is not the gateway\'s');
        $this->runTask($now + 3600);
        self::assertStringContainsString('Klucz w ustawieniach możesz już zmienić', $this->notice());
        self::assertFalse(ReportSender::keyIsLocked($this->forum->platform(), self::fingerprint()));

        $this->gateway->withdrawals = [RecordingTransport::refused(503, 'magazyn_niedostepny', 3600)];
        $this->runTask($now + 7200);
        self::assertSame('magazyn_niedostepny', $this->forum->platform()->openWithdrawals()[0]['error_code'], 'the guard');
        self::assertFalse(ReportSender::keyIsLocked($this->forum->platform(), self::fingerprint()), 'one such answer is enough');

        $this->forum->platform()->markRelayed(self::fingerprint(), self::GATEWAY, 1, $now + 14400);
        self::assertTrue(ReportSender::keyIsLocked($this->forum->platform(), self::fingerprint()), 'the key worked again since');
    }

    /**
     * A revoked key: the new one may be typed at once, and the old one's withdrawal goes on.
     * One post's withdrawal, confirmed, is no confirmation for the rest of the key's texts.
     */
    public function testOnlyAWithdrawalOfEverythingEndsTheRecordOfAKeysTexts(): void
    {
        $this->relayedText();
        $this->relayedText('Drugi przekazany tekst.');
        $consent = $this->otherProcess()['consent'];
        self::assertTrue($consent->withdrawOne((int)$this->reports()[0]['rid'], TIME_NOW));
        $this->runTask(TIME_NOW + 60);
        self::assertCount(1, $this->sentWithdrawals(), 'the guard: confirmed');
        self::assertNotSame([], $this->forum->platform()->relayed());
        $this->saveSettings([], ['minos_api_key' => self::OTHER_KEY]);
        self::assertSame(Forum::KEY, $this->forum->mybb->settings['minos_api_key'], 'refused');

        self::assertTrue($consent->withdrawOne((int)$this->reports()[1]['rid'], TIME_NOW + 60));
        $this->gateway->withdrawals = [RecordingTransport::refused(401, 'brak_klucza')];
        $this->runTask(TIME_NOW + 120);
        $this->saveSettings([], ['minos_api_key' => self::OTHER_KEY]);
        self::assertSame(self::OTHER_KEY, $this->forum->mybb->settings['minos_api_key']);
        $this->runTask(TIME_NOW + 180);
        self::assertSame([['wszystkie', '']], $this->open());
        self::assertSame([self::fingerprint()], array_column($this->forum->platform()->openWithdrawals(), 'key_fp'));
        self::assertCount(2, $this->sentWithdrawals(), 'none under the new key');
    }

    public function testAWithdrawalNeverGoesUnderAnotherKey(): void
    {
        $this->relayedText();
        $this->forum->set(['minos_api_key' => self::OTHER_KEY, Settings::REPORT_CONSENT => '0']); // past the form
        $this->runTask(TIME_NOW + 60);
        self::assertSame([], $this->sentWithdrawals());
        self::assertStringContainsString('czeka na klucz API, pod którym je przekazano', $this->notice());

        $this->forum->set(['minos_api_key' => Forum::KEY]);
        $this->runTask(TIME_NOW + 120);
        self::assertSame(Forum::KEY, end($this->gateway->requests)['key']);
        self::assertSame([], $this->open());
    }

    /**
     * The consent was on and off again with no text sent, the gateway did not confirm, and the
     * key was replaced, as it may be then: nothing is left to withdraw, nor a key to do it with.
     */
    public function testAWithdrawalThatCoversNothingEndsWithItsKey(): void
    {
        $this->consent();
        $this->saveSettings([Settings::REPORT_CONSENT => '0']);
        $this->gateway->withdrawals = [RecordingTransport::refused(503, 'wycofanie_niedostepne', 60)];
        $now = time(); // the form saved by it, not by `TIME_NOW`, which is the suite's beginning
        $this->runTask($now);
        $this->runTask($now + 30);
        self::assertSame([['wszystkie', '']], $this->open(), 'its key is still set: it is sent again');

        $this->saveSettings([], ['minos_api_key' => self::OTHER_KEY]);
        $this->runTask($now + 60);
        self::assertSame([[], ''], [$this->open(), $this->notice()]);
        self::assertSame([['withdraw_retry', 'wycofanie_niedostepne'], ['withdraw_void', '']], $this->events());
        self::assertCount(1, $this->sentWithdrawals(), 'never under another key');
    }

    /** One of a replaced key that did relay a text waits for that key, also with the consent on. */
    public function testAWithdrawalThatCoversATextIsNotDroppedWithItsKey(): void
    {
        $this->relayedText();
        self::assertTrue($this->otherProcess()['consent']->withdrawOne((int)$this->reports()[0]['rid'], TIME_NOW));
        self::assertCount(1, $this->open());
        $this->forum->set(['minos_api_key' => self::OTHER_KEY]); // past the form
        $this->runTask(TIME_NOW + 60);
        self::assertSame([['wszystkie', '']], $this->open(), 'everything of the old key, that text with it');
    }

    /**
     * A new key is a leaving for the old one, whatever the consent: what went under the old key
     * is withdrawn under it alone, and what waits goes under the new one. No answer to the new
     * key ends that; with the old key gone it ends 30 days later, and says so.
     */
    public function testAReplacedKeyIsWithdrawnUnderItselfOrEndsLoudlyAfterThirtyDays(): void
    {
        $this->relayedText();
        $this->reported('Tekst, który czekał na nowy klucz.');
        $this->gateway->requests = [];
        $this->forum->set(['minos_api_key' => self::OTHER_KEY]); // past the form: a restored database
        $now = TIME_NOW + 60;
        $this->runTask($now);
        self::assertSame([self::OTHER_KEY], array_column($this->gateway->requests, 'key'));
        self::assertSame('Tekst, który czekał na nowy klucz.', $this->sentReports()[0]['tekst'] ?? '');
        self::assertSame([['wszystkie', '']], $this->open());
        self::assertStringContainsString('kod: inny_klucz', $this->notice());

        $this->saveSettings([Settings::REPORT_CONSENT => '0']);
        $this->runTask($now + 86400);
        self::assertSame([['wszystkie' => true]], $this->sentWithdrawals(), 'the guard: the new key\'s was confirmed');
        self::assertSame([self::fingerprint()], array_column($this->forum->platform()->openWithdrawals(), 'key_fp'));
        self::assertCount(1, array_keys($this->events(), ['withdraw_waits', 'inny_klucz'], true), 'logged once');

        $this->runTask($now + 30 * 86400);
        self::assertCount(1, $this->open());
        $this->runTask($now + 30 * 86400 + 1);
        self::assertSame([[], []], [$this->open(), $this->forum->platform()->relayed()]);
        self::assertContains(['withdraw_dropped', 'inny_klucz'], $this->events());
        $this->saysItEnded('inny_klucz', $now + 30 * 86400 + 1);
        self::assertCount(1, $this->sentWithdrawals());
    }

    /** Back in time: sent, and its days are not counted on. */
    public function testAReplacedKeyThatComesBackWithdrawsItsTexts(): void
    {
        $this->relayedText();
        $this->gateway->requests = [];
        $this->forum->set(['minos_api_key' => self::OTHER_KEY]);
        $this->runTask(TIME_NOW + 60);
        $this->forum->set(['minos_api_key' => Forum::KEY]);
        $this->gateway->withdrawals = [ReportTransport::silence()];
        $this->runTask(TIME_NOW + 29 * 86400);
        self::assertSame(['0', 'siec'], [(string)$this->forum->platform()->openWithdrawals()[0]['waits_since'],
            $this->forum->platform()->openWithdrawals()[0]['error_code']]);
        $this->runTask(TIME_NOW + 40 * 86400);
        self::assertSame([Forum::KEY, Forum::KEY], array_column($this->gateway->requests, 'key'));
        self::assertSame([[], ''], [$this->open(), $this->notice()]);
    }

    /** The run began with the old key: after the change it sends no withdrawal under it (R5). */
    public function testAKeyReplacedDuringARunStopsItsWithdrawals(): void
    {
        $this->relayedText();
        $this->forum->platform()->markRelayed(self::fingerprint(), self::OTHER_GATEWAY, 1, TIME_NOW);
        $this->gateway->requests = [];
        $this->consent('0');
        $this->gateway->during = [function (): void {
            $this->forum->set(['minos_api_key' => self::OTHER_KEY]);
        }];
        $now = time();
        $this->runTask($now);
        self::assertCount(1, $this->gateway->requests);
        $row = $this->forum->platform()->openWithdrawals()[0];
        self::assertSame(['0', '0'], [(string)$row['attempts'], (string)$row['retry_at']], 'as if it was never taken');
        $this->forum->set(['minos_api_key' => Forum::KEY]);
        $this->runTask($now);
        self::assertSame([[], 2], [$this->open(), count($this->gateway->requests)]);
    }

    /** The same with no run since the key was replaced: nothing to send, nothing to warn about. */
    public function testADeactivationDoesNotWarnAboutAReplacedKeyThatRelayedNothing(): void
    {
        $this->forum->platform()->withdraw(ReportSender::ALL, '', self::fingerprint(self::OTHER_KEY), self::GATEWAY, TIME_NOW);
        $GLOBALS['message'] = 'OK';
        minos_deactivate();
        self::assertSame([[], 'OK', []], [$this->open(), $GLOBALS['message'], $this->gateway->requests]);
    }

    // ---------------------------------------------------------------- the address (R6, R7)

    /**
     * The text is at the review of the gateway it was sent to: its withdrawal goes there, under
     * the same key, though the settings name another gateway by then. What another one confirms
     * says nothing about it.
     */
    public function testAWithdrawalGoesToTheGatewayTheTextWentTo(): void
    {
        $this->relayedText();
        $this->saveSettings(['minos_gateway_url' => self::OTHER_GATEWAY]);
        $this->gateway->requests = [];
        $this->saveSettings([Settings::REPORT_CONSENT => '0']);
        $this->gateway->withdrawals = [ReportTransport::withdrawn(), ReportTransport::silence()];
        $now = time();
        $this->runTask($now);
        self::assertSame([[self::OTHER_GATEWAY, Forum::KEY], [self::GATEWAY, Forum::KEY]], $this->whereTo(),
            'and no wait of one gateway holds the other\'s');
        self::assertSame([self::GATEWAY], array_column($this->forum->platform()->relayed(), 'gateway'));
        self::assertTrue(ReportSender::keyIsLocked($this->forum->platform(), self::fingerprint()));
        self::assertStringContainsString('pod poprzednim adresem bramy, ' . self::GATEWAY, $this->notice());
        self::assertStringContainsString('siec', $this->notice());

        $this->gateway->requests = [];
        $this->runTask($now + 60);
        self::assertSame([[self::GATEWAY, Forum::KEY]], $this->whereTo());
        self::assertSame([[], [], ''], [$this->open(), $this->forum->platform()->relayed(), $this->notice()]);
        self::assertFalse(ReportSender::keyIsLocked($this->forum->platform(), self::fingerprint()));
    }

    /** Changed while the text is on its way, and to something no request can go to. */
    public function testAnAddressReplacedWhileATextIsOnItsWayDoesNotLoseTheWithdrawal(): void
    {
        $this->consent();
        $this->reported('Tekst w drodze.');
        $this->gateway->reports = [ReportTransport::silence()];
        $this->gateway->withdrawals = [ReportTransport::silence()];
        $this->gateway->during = [function (): void {
            $this->saveSettings(['minos_gateway_url' => 'nie-adres', Settings::REPORT_CONSENT => '0']);
        }];
        $now = time() + 60; // later than the form's own clock
        $this->runTask($now);
        self::assertArrayHasKey('tekst', $this->sentReports()[0], 'the guard: the text had left');
        self::assertCount(1, $this->open(), 'the guard: not confirmed');
        $this->runTask($now + 60);
        self::assertSame([['wszystkie' => true], ['wszystkie' => true]], $this->sentWithdrawals());
        self::assertSame(self::GATEWAY, end($this->gateway->requests)['url']);
        self::assertSame([[], []], [$this->open(), $this->forum->platform()->relayed()]);
    }

    /** Sent with no answer to one gateway, then again to the next: either may have the text. */
    public function testOnePostsTextIsWithdrawnFromEveryGatewayItWentTo(): void
    {
        $this->relayedText('Inny, wcześniejszy tekst.'); // under the first address, long before
        $this->forum->pdo->exec('UPDATE mybb_minos_relayed SET relayed_at=relayed_at-900');
        $pid = $this->reported('Tekst bez odpowiedzi.');
        $this->gateway->reports = [ReportTransport::silence()];
        $this->runTask();
        $this->saveSettings(['minos_gateway_url' => self::OTHER_GATEWAY]);
        $this->runTask(TIME_NOW + 60);
        self::assertSame('sent', $this->reports()[1]['status'], 'the guard: the second gateway took it');

        $this->gateway->requests = [];
        self::assertTrue($this->otherProcess()['consent']->withdrawOne((int)$this->reports()[1]['rid'], TIME_NOW + 60));
        $this->runTask(TIME_NOW + 120);
        self::assertSame([['id' => 'mybb:' . $pid], ['id' => 'mybb:' . $pid]], $this->sentWithdrawals());
        self::assertEqualsCanonicalizing([[self::GATEWAY, Forum::KEY], [self::OTHER_GATEWAY, Forum::KEY]], $this->whereTo());
        self::assertSame('0', (string)$this->reports()[1]['text_at']);
        self::assertNotSame('0', (string)$this->reports()[0]['text_at'], 'the other post\'s text stays');
    }

    /** With no answer from the first, its withdrawal is what is left, and it is told. */
    public function testAnUninstallAsksEveryGatewayATextWentToOnce(): void
    {
        $this->relayedText();
        $this->saveSettings(['minos_gateway_url' => self::OTHER_GATEWAY]);
        $this->gateway->requests = [];
        $this->gateway->withdrawals = [ReportTransport::withdrawn(), ReportTransport::silence()];
        $this->uninstall(true);
        self::assertSame([[self::OTHER_GATEWAY, Forum::KEY], [self::GATEWAY, Forum::KEY]], $this->whereTo());
        self::assertStringContainsString('UWAGA', (string)$this->forum->lang->success_plugin_uninstalled);
        self::assertSame([self::GATEWAY], array_column($this->forum->platform()->openWithdrawals(), 'gateway'));
    }

    public function testAnUninstallNeverWaitsForMoreThanThreeGateways(): void
    {
        for ($i = 1; $i <= ReportSender::LAST_CHANCE + 1; $i++) {
            $this->forum->platform()->markRelayed(self::fingerprint(), 'https://brama' . $i . '.example.com', $i, TIME_NOW);
        }
        $this->uninstall(true);
        self::assertCount(ReportSender::LAST_CHANCE, $this->gateway->requests);
        self::assertSame(self::GATEWAY, $this->gateway->requests[0]['url'], 'the one that is set is always asked');
        self::assertStringContainsString('UWAGA', (string)$this->forum->lang->success_plugin_uninstalled);
    }

    /** Nobody answers at the address any more: 30 days after it was replaced, and says so. */
    public function testAReplacedAddressThatNeverConfirmsEndsLoudlyAfterThirtyDays(): void
    {
        $this->relayedText();
        $this->saveSettings(['minos_gateway_url' => self::OTHER_GATEWAY]);
        $this->saveSettings([Settings::REPORT_CONSENT => '0']);
        $this->gateway->withdrawals = [ReportTransport::withdrawn()] + array_fill(0, 9, ReportTransport::silence());
        $now = time();
        $this->runTask($now);
        $this->runTask($now + 30 * 86400);
        self::assertSame([['wszystkie', '']], $this->open());
        self::assertStringContainsString('pod poprzednim adresem bramy, ' . self::GATEWAY, $this->notice());
        self::assertCount(3, $this->sentWithdrawals(), 'the guard: asked for again there');

        $this->runTask($now + 30 * 86400 + 1);
        self::assertSame([[], []], [$this->open(), $this->forum->platform()->relayed()]);
        self::assertContains(['withdraw_dropped', 'inny_adres'], $this->events());
        self::assertFalse(ReportSender::keyIsLocked($this->forum->platform(), self::fingerprint()));
        $this->saysItEnded('inny_adres', $now + 30 * 86400 + 1);
    }

    /** Set again in time: its days are not counted on. */
    public function testAnAddressThatComesBackIsAskedWithoutAnEnd(): void
    {
        $this->relayedText();
        $this->saveSettings(['minos_gateway_url' => self::OTHER_GATEWAY]);
        $this->consent('0');
        $this->gateway->withdrawals = array_fill(0, 9, ReportTransport::silence());
        $this->runTask(time());
        $this->saveSettings(['minos_gateway_url' => self::GATEWAY]);
        $this->runTask(time() + 29 * 86400);
        $this->runTask(time() + 40 * 86400);
        self::assertSame([['wszystkie', '']], $this->open());
    }

    // ---------------------------------------------------------------- a revoked key and its lock (R6)

    /** One address never answers, and the gateway that is set does not know the key: a new one is taken at once. */
    public function testADeadOldAddressDoesNotKeepARevokedKeyLocked(): void
    {
        $this->relayedText();
        $this->saveSettings(['minos_gateway_url' => self::OTHER_GATEWAY]);
        $this->relayedText('Tekst pod nowym adresem.');
        $this->saveSettings([Settings::REPORT_CONSENT => '0']);
        $this->gateway->withdrawals = [RecordingTransport::refused(401, 'brak_klucza'), ReportTransport::silence()];
        $now = time();
        $this->runTask($now);
        self::assertSame([self::OTHER_GATEWAY, self::GATEWAY], array_column(array_slice($this->gateway->requests, -2), 'url'),
            'the guard: which answered what');
        $this->takesANewKey();

        $this->runTask($now + 60);
        self::assertCount(2, $this->open(), 'both go on for the old key');
        $this->runTask($now + 60 + 30 * 86400 + 1);
        self::assertSame([[], []], [$this->open(), $this->forum->platform()->relayed()]);
        self::assertStringContainsString('zakończyło się bez potwierdzenia', $this->notice());
    }

    /**
     * A mistyped address may have got a text; the right one confirmed the withdrawal, and later
     * the key was revoked: nothing is left to withdraw there, but it answers about the key.
     */
    public function testAMistypedAddressDoesNotKeepARevokedKeyLocked(): void
    {
        $this->saveSettings(['minos_gateway_url' => self::OTHER_GATEWAY]);
        $this->gateway->reports = [ReportTransport::silence()];
        $this->relayedText();
        $this->saveSettings(['minos_gateway_url' => self::GATEWAY]);
        $this->saveSettings([Settings::REPORT_CONSENT => '0']);
        $this->gateway->withdrawals = [ReportTransport::withdrawn(), ReportTransport::silence()];
        $this->runTask(time());
        self::assertSame([self::OTHER_GATEWAY], array_column($this->forum->platform()->openWithdrawals(), 'gateway'),
            'the guard: the right one confirmed');
        $this->refusesANewKey();

        $this->as(self::UID);
        $this->gateway->posts = [RecordingTransport::refused(401, 'brak_klucza')];
        $this->heldReply('Post pod unieważnionym kluczem.');
        $this->takesANewKey();
        self::assertSame([['wszystkie', '']], $this->open());
    }

    /** The consent stands, and a report is what meets the refusal: nothing has to be switched off. */
    public function testAReportRefusedForItsKeyUnlocksItWithTheConsentOn(): void
    {
        $this->relayedText();
        $this->refusesANewKey();
        $this->reported('Drugi tekst.');
        $this->gateway->reports = [RecordingTransport::refused(401, 'brak_klucza')];
        $this->runTask(TIME_NOW + 60);
        $this->takesANewKey();

        $this->runTask(TIME_NOW + 120);
        self::assertSame([['wszystkie', '']], $this->open(), 'the new key is a leaving for the old one');
        self::assertSame([self::fingerprint()], array_column($this->forum->platform()->openWithdrawals(), 'key_fp'));
        self::assertSame('1', $this->forum->platform()->storedSetting(Settings::REPORT_CONSENT));
        $this->runTask(TIME_NOW + 120 + 30 * 86400 + 1);
        self::assertSame([], $this->open());
        self::assertStringContainsString('kod: inny_klucz', $this->notice());
    }

    public function testATextThatLeftAfterTheRefusalLocksTheKeyAgain(): void
    {
        $this->relayedText();
        $this->as(self::UID);
        $this->gateway->posts = [RecordingTransport::refused(401, 'brak_klucza')];
        $this->heldReply('Post odrzucony.');
        self::assertFalse(ReportSender::keyIsLocked($this->forum->platform(), self::fingerprint()));
        self::assertTrue($this->locked(self::OTHER_KEY), 'the refusal says nothing about another key');
        $this->reported('Tekst po powrocie klucza.');
        $this->runTask(TIME_NOW + 60);
        $this->refusesANewKey();
    }

    /** A replaced address knows nothing about the key at the gateway that is set. */
    public function testARefusalFromAReplacedAddressUnlocksNothingElse(): void
    {
        $this->relayedText();
        $this->saveSettings(['minos_gateway_url' => self::OTHER_GATEWAY]);
        $this->relayedText('Tekst pod nowym adresem.');
        $this->saveSettings([Settings::REPORT_CONSENT => '0']);
        $this->gateway->withdrawals = [ReportTransport::silence(), RecordingTransport::refused(401, 'brak_klucza')];
        $this->runTask(time());
        self::assertSame(self::GATEWAY, end($this->gateway->requests)['url'], 'the guard: the old one refused it');
        $this->refusesANewKey();
    }

    /** Nothing was sent to the address that is gone: nothing is there to withdraw. */
    public function testAWithdrawalThatCoversNothingEndsWithItsAddress(): void
    {
        $this->consent();
        $this->saveSettings([Settings::REPORT_CONSENT => '0']);
        $this->saveSettings(['minos_gateway_url' => self::OTHER_GATEWAY]);
        $this->runTask(time());
        self::assertSame([[], []], [$this->gateway->requests, $this->open()]);
        self::assertContains(['withdraw_void', ''], $this->events());
    }

    /** The files of this version over tables from before the address was kept. */
    public function testRowsFromBeforeTheAddressWasKeptAreWithdrawnAtTheAddressSet(): void
    {
        $this->relayedText();
        foreach (['minos_reports', 'minos_withdrawals', 'minos_relayed'] as $table) {
            // Built again without the column: SQLite drops one only since 3.35.
            $sql = (string)$this->forum->pdo->query("SELECT sql FROM sqlite_master WHERE name='mybb_" . $table . "'")->fetchColumn();
            $older = preg_replace('/,\s*gateway [^,)]*/', '', $sql, 1, $dropped);
            self::assertSame(1, $dropped, 'the guard: ' . $sql);
            $rows = $this->forum->pdo->query('SELECT * FROM mybb_' . $table)->fetchAll(\PDO::FETCH_ASSOC);
            $this->forum->pdo->exec('DROP TABLE mybb_' . $table);
            $this->forum->pdo->exec($older);
            foreach ($rows as $row) {
                unset($row['gateway']);
                $this->forum->db->insert_query($table, $row);
            }
        }
        $this->consent('0');
        $this->runTask(time());
        self::assertSame([], $this->sentWithdrawals(), 'not before the activation');
        self::assertSame([], $this->events(), 'and with no database error');

        minos_activate();
        $this->runTask(time());
        self::assertSame([['wszystkie' => true]], $this->sentWithdrawals());
        self::assertSame(self::GATEWAY, end($this->gateway->requests)['url']);
        self::assertSame([[], []], [$this->open(), $this->forum->platform()->relayed()]);
    }

    /** Counted from the first `brak_klucza`, not from the withdrawal, and ended by one after them. */
    public function testAWithdrawalOfAnUnknownKeyEndsThirtyDaysAfterTheFirstSuchAnswer(): void
    {
        $this->relayedText();
        $this->saveSettings([Settings::REPORT_CONSENT => '0', 'minos_enabled' => '0']);
        $now = time();
        $this->gateway->withdrawals = [RecordingTransport::refused(503, 'wycofanie_niedostepne')];
        $this->runTask($now);
        $this->gateway->withdrawals = array_fill(0, 10, RecordingTransport::refused(401, 'brak_klucza'));
        $first = $now + 31 * 86400;
        $this->runTask($first);
        $this->runTask($first + 300);
        self::assertSame([['wszystkie', '']], $this->open(), 'the administrator has time to read it');
        $this->runTask($first + 30 * 86400);
        self::assertCount(1, $this->open());
        self::assertNotSame('', $this->notice());

        $this->runTask($first + 30 * 86400 + 3600);
        self::assertSame([[], []], [$this->open(), $this->forum->platform()->relayed()]);
        self::assertContains(['withdraw_dropped', 'brak_klucza'], $this->events());
        $this->saysItEnded('brak_klucza', $first + 30 * 86400 + 3600);
        $this->runTask($first + 31 * 86400);
        self::assertSame([], $this->open(), 'and is not asked for again');
    }

    /** A `503` neither ends the 30 days nor starts them again; the record outlives them too (R6). */
    public function testAnotherAnswerThanBrakKluczaNeitherEndsNorResetsTheThirtyDays(): void
    {
        $this->relayedText();
        $this->saveSettings([Settings::REPORT_CONSENT => '0', 'minos_enabled' => '0']);
        $now = time();
        $this->gateway->withdrawals = [RecordingTransport::refused(401, 'brak_klucza'), RecordingTransport::refused(503, 'magazyn_niedostepny', 86400)];
        $this->runTask($now);
        $this->runTask($now + 29 * 86400);
        $this->gateway->withdrawals = [RecordingTransport::refused(503, 'magazyn_niedostepny', 30)];
        $this->runTask($now + 40 * 86400);
        self::assertSame([['wszystkie', '']], $this->open());
        self::assertNotSame([], $this->forum->platform()->relayed());
        self::assertSame([], $this->reports(), 'the guard: what is kept 30 days is gone');

        $this->gateway->withdrawals = [RecordingTransport::refused(401, 'brak_klucza')];
        $this->runTask($now + 40 * 86400 + 3600);
        self::assertSame([[], []], [$this->open(), $this->forum->platform()->relayed()]);
    }

    /** Leaving is no moment to give up: what the gateway refuses then stays, and is told. */
    public function testADeactivationDoesNotEndAWithdrawalOfAnUnknownKey(): void
    {
        $this->relayedText();
        $this->consent('0');
        $this->gateway->withdrawals = array_fill(0, 2, RecordingTransport::refused(401, 'brak_klucza'));
        $this->runTask(time() - 31 * 86400);
        $GLOBALS['message'] = '';
        minos_deactivate();
        self::assertSame([['wszystkie', '']], $this->open());
        self::assertStringContainsString('UWAGA', $GLOBALS['message']);
    }

    // ---------------------------------------------------------------- leaving (R7)

    public function testDeactivationWithdrawsWhatWasRelayedInOneRequest(): void
    {
        $this->relayedText();
        $this->reported('Tekst, który jeszcze czeka.');
        $GLOBALS['message'] = 'The selected plugin has been deactivated successfully.';
        minos_deactivate();
        self::assertSame([['wszystkie' => true]], $this->sentWithdrawals());
        self::assertSame(10, end($this->gateway->requests)['timeout']);
        self::assertSame([[], []], [$this->open(), $this->forum->platform()->relayed()]);
        self::assertStringNotContainsString('jeszcze czeka', $this->stored());
        self::assertSame('The selected plugin has been deactivated successfully.', $GLOBALS['message'], 'nothing to tell');
    }

    public function testADeactivationWithNothingToWithdrawSendsNothing(): void
    {
        $this->reported();
        $GLOBALS['message'] = 'OK';
        minos_deactivate();
        self::assertSame([[], 'OK'], [$this->sentWithdrawals(), $GLOBALS['message']]);
    }

    /**
     * @dataProvider unconfirmed
     */
    public function testADeactivationTheGatewayDoesNotConfirmIsLoudAndFinishedOnActivation($answer): void
    {
        $this->relayedText();
        $GLOBALS['message'] = 'The selected plugin has been deactivated successfully.';
        $this->gateway->withdrawals = [$answer];
        minos_deactivate();
        self::assertStringContainsString('successfully. UWAGA: brama nie potwierdziła wycofania zgody', $GLOBALS['message']);
        self::assertContains(['withdraw_left', ''], $this->events());
        self::assertSame('0', (string)$this->task()['enabled'], 'deactivated all the same');
        self::assertSame([['wszystkie', '']], $this->open());

        minos_activate();
        $this->runTask(time() + ReportSender::STALE_S);
        self::assertSame([[], []], [$this->open(), $this->forum->platform()->relayed()]);
    }

    /** @return array<string,array{0:mixed}> */
    public function unconfirmed(): array
    {
        return ['no answer' => [ReportTransport::silence()], 'a refusal' => [RecordingTransport::refused(502, 'wycofanie_nieudane')],
            'a page in its place' => [['status' => 200, 'body' => 'OK']], 'an error' => [new \RuntimeException(Moderation::SECRET_TEXT)]];
    }

    public function testADeactivationThatCannotStoreTheWithdrawalIsLoud(): void
    {
        $this->relayedText();
        $this->forum->db->beforeNextWrite('INSERT INTO mybb_minos_withdrawals', static function (): void {
            throw new \RuntimeException(Moderation::SECRET_TEXT);
        });
        $GLOBALS['message'] = '';
        minos_deactivate();
        self::assertStringContainsString('UWAGA', $GLOBALS['message']);
        self::assertSame([['error', 'withdraw']], $this->events());
        self::assertSame('0', (string)$this->task()['enabled']);
    }

    /**
     * The task is off afterwards: the run that has the text on its way withdraws it itself, also
     * when the deactivation's clock reads a later second than the run's.
     *
     * @dataProvider clocks
     */
    public function testATextOnItsWayDuringADeactivationIsWithdrawnByTheRunThatSentIt(int $aheadS): void
    {
        $this->relayedText('Wcześniejszy tekst.');
        $this->reported('Tekst w drodze.');
        $other = $this->otherProcess();
        $GLOBALS['message'] = '';
        $now = time();
        $this->gateway->during = [static function () use ($other, $now, $aheadS): void {
            $other['installer']->deactivate($now + $aheadS);
        }];
        $this->runTask($now);

        self::assertSame([['wszystkie' => true]], array_values($other['gateway']->sentTo(Gateway::WITHDRAWAL_PATH)),
            'what was there before goes at once');
        self::assertStringContainsString('UWAGA', $GLOBALS['message'], 'it does not cover the text on its way');
        self::assertArrayHasKey('tekst', $this->sentReports()[1], 'the guard: the text had left');
        self::assertSame([['wszystkie' => true]], $this->sentWithdrawals(), 'and once more after it');
        self::assertSame([[], []], [$this->open(), $this->forum->platform()->relayed()]);
    }

    /** @return array<string,array{0:int}> */
    public function clocks(): array
    {
        return ['the same second' => [0], 'the next second' => [1], 'another machine\'s clock' => [60]];
    }

    /**
     * The deactivation waits for the gateway; a moderator decides, and a run that MyBB had
     * already started reaches its steps. No text leaves after the withdrawal, and the post that
     * waits for its verdict is sent again after the next activation (F9).
     *
     * @dataProvider waysToLeave
     */
    public function testARunInsideTheDeactivationsRequestSendsNothingAndUndoesNothing(bool $uninstall): void
    {
        $this->relayedText();
        $this->as(self::UID);
        $waiting = $this->heldReply('Czeka na werdykt.');
        $blocked = $this->assessed('zablokowane', 'Tekst z ostatniej chwili.');
        $before = count($this->gateway->requests);
        $run = null;
        $this->gateway->during = [function () use ($blocked, &$run): void {
            self::assertSame('0', (string)$this->task()['enabled'], 'no run may start from here on');
            $this->moderate()->approve_posts([$blocked]);
            $run = $this->runInAnotherProcess(time() + 1);
        }];
        $GLOBALS['message'] = 'OK';
        if ($uninstall) {
            $this->uninstall(true);
        } else {
            minos_deactivate();
        }

        self::assertInstanceOf(ReportTransport::class, $run, 'the guard: it ran');
        self::assertSame([], $run->requests);
        self::assertCount($before + 1, $this->gateway->requests, 'the withdrawal alone');
        self::assertSame([['wszystkie' => true]], $this->sentWithdrawals());
        self::assertSame([[], [], 'OK'], [$this->open(), $this->forum->platform()->relayed(), $GLOBALS['message']]);
        self::assertStringNotContainsString('ostatniej chwili', $this->stored(), 'nothing would delete it');
        self::assertSame('0', (string)$this->reports()[1]['attempts'], 'the report waits, with labels only');
        if ($uninstall) {
            return;
        }

        minos_activate();
        $this->runTask(TIME_NOW + 10800);
        self::assertSame(Status::PENDING, $this->forum->row($waiting)['status'], 'sent again, not timed out');
        self::assertNotContains(['timeout', ''], $this->events());
        self::assertArrayNotHasKey('tekst', $this->sentReports()[1]);
    }

    /** @return array<string,array{0:bool}> */
    public function waysToLeave(): array
    {
        return ['a deactivation' => [false], 'an uninstall that keeps the tables' => [true]];
    }

    /**
     * The request died while it waited for the gateway: MyBB still lists the plugin as active, and
     * its task is off for good. Every ACP page says so, also with the plugin switched off, until
     * a person deactivates it again.
     *
     * @dataProvider waysToLeave
     */
    public function testADeactivationKilledHalfWayIsToldUntilItIsDoneAgain(bool $uninstall): void
    {
        $this->relayedText();
        $this->forum->set(['minos_enabled' => '0']);
        self::assertSame('', $this->notice(), 'the guard: nothing else to tell');
        $during = '';
        $this->gateway->during = [function () use (&$during): void {
            $during = $this->notice(); // what the database holds when the request dies here
        }];
        if ($uninstall) {
            $this->uninstall(true);
            $this->forum->install([], $this->gateway);
            self::assertSame('', $this->notice(), 'a new install starts clean');
        } else {
            minos_deactivate();
        }
        self::assertStringContainsString('nie dobiegło końca', $during);
        self::assertStringContainsString('dezaktywuj wtyczkę jeszcze raz', $during);
        self::assertStringContainsString(date('Y-m-d'), $during);
        if ($uninstall) {
            return;
        }

        self::assertStringContainsString('nie dobiegło końca', $this->notice(), 'MyBB still lists it as active');
        $this->forum->cache->update('plugins', ['active' => []]);
        self::assertSame('', $this->notice(), 'deactivated: MyBB calls none of its hooks');
        $this->forum->cache->update('plugins', ['active' => ['minos' => 'minos']]);
        minos_activate();
        self::assertSame('', $this->notice());
    }

    /** A run that had already found the plugin on may still clear the mark of F9: activation restores it. */
    public function testAnActivationRestoresTheMarkAnOverlappingRunCleared(): void
    {
        $this->as(self::UID);
        $waiting = $this->heldReply('Czeka na werdykt.');
        minos_deactivate();
        $platform = $this->forum->platform();
        $platform->setState(Task::SWITCHED_OFF, null);
        minos_activate();
        self::assertNull($platform->state(Installer::LEAVING));
        $this->runTask(TIME_NOW + 10800);
        self::assertSame(Status::PENDING, $this->forum->row($waiting)['status']);
    }

    /** That run died instead: the withdrawal is still there, and was told. */
    public function testATextOnItsWayWhoseRunDiedKeepsTheWithdrawalOpen(): void
    {
        $this->consent();
        $this->reported('Tekst w drodze.');
        $platform = $this->forum->platform();
        $rid = (int)$this->reports()[0]['rid'];
        $platform->claimReport($rid, time(), time() - ReportSender::STALE_S);
        $platform->markRelayed(self::fingerprint(), self::GATEWAY, $rid, time());
        $GLOBALS['message'] = '';
        minos_deactivate();
        self::assertStringContainsString('UWAGA', $GLOBALS['message']);
        self::assertSame([['wszystkie', '']], $this->open());
        self::assertNotSame([], $platform->relayed());
    }

    public function testUninstallWithdrawsEverythingFirstInOneRequest(): void
    {
        $this->relayedText();
        // Withdrawals that waited: one of everything takes their place.
        $this->forum->platform()->withdraw(ReportSender::ONE, 'mybb:1', self::fingerprint(), self::GATEWAY, TIME_NOW);
        $this->gateway->during = [function (): void {
            self::assertTrue(minos_is_installed(), 'nothing is removed before the answer');
            self::assertTrue($this->forum->db->table_exists('minos_reports'));
        }];
        $sent = count($this->gateway->requests);
        $this->uninstall();
        self::assertCount($sent + 1, $this->gateway->requests, 'one request, deactivation included');
        self::assertSame([['wszystkie' => true]], $this->sentWithdrawals());
        self::assertSame([Forum::KEY, 10], [end($this->gateway->requests)['key'], end($this->gateway->requests)['timeout']]);
        self::assertSame('The selected plugin has been uninstalled successfully.', $this->forum->lang->success_plugin_uninstalled);
        foreach (['minos_reports', 'minos_withdrawals', 'minos_relayed', 'minos_pending', 'minos_log'] as $table) {
            self::assertFalse($this->forum->db->table_exists($table), $table);
        }
        self::assertSame([], array_filter(array_keys($this->forum->cache->stored()), static function (string $name): bool {
            return strncmp($name, Platform::STATE_PREFIX, strlen(Platform::STATE_PREFIX)) === 0;
        }));
    }

    /**
     * R7 has no condition: the consent is off and nothing is recorded as relayed, perhaps because
     * the database was restored; the uninstall asks all the same, under the key that is set.
     *
     * @dataProvider lostRecords
     */
    public function testAnUninstallAlwaysAsksWhateverTheRecordSays(string $lost, bool $confirmed): void
    {
        if ($lost === 'tables') {
            foreach (['minos_reports', 'minos_withdrawals', 'minos_relayed'] as $table) {
                $this->forum->pdo->exec('DROP TABLE mybb_' . $table);
            }
        } else {
            // One of a replaced key that covers nothing neither goes in its place nor stops it.
            $this->forum->platform()->withdraw(ReportSender::ALL, '', self::fingerprint(self::OTHER_KEY), self::GATEWAY, TIME_NOW);
        }
        $this->gateway->withdrawals = $confirmed ? [] : [ReportTransport::silence()];
        $this->uninstall(true);

        self::assertSame([['wszystkie' => true]], $this->sentWithdrawals());
        self::assertSame(Forum::KEY, $this->gateway->requests[0]['key']);
        $loud = strpos((string)$this->forum->lang->success_plugin_uninstalled, 'UWAGA') !== false;
        self::assertSame([!$confirmed, !$confirmed], [$loud, in_array(['withdraw_left', ''], $this->events(), true)]);
        self::assertSame($confirmed ? [] : [['wszystkie', '']], $this->open());
    }

    /** @return array<string,array{0:string,1:bool}> */
    public function lostRecords(): array
    {
        return ['no record, confirmed' => ['rows', true], 'no record, no answer' => ['rows', false],
            'no tables, confirmed' => ['tables', true], 'no tables, no answer' => ['tables', false]];
    }

    /** Installed again with no key yet, the plugin keeps that withdrawal for the same key. */
    public function testAnUnconfirmedUninstallWaitsForItsKeyAfterANewInstall(): void
    {
        $this->relayedText();
        $this->gateway->withdrawals = [ReportTransport::silence()];
        $this->uninstall(true);
        $this->forum->install(['minos_api_key' => '', 'minos_enabled' => '0'], $this->gateway);
        $this->runTask(time() + ReportSender::STALE_S);
        $this->runTask(time() + 29 * 86400);
        self::assertSame([['wszystkie', '']], $this->open(), 'its text is still at the review');

        $this->forum->set(['minos_api_key' => Forum::KEY]);
        $this->runTask(time() + 29 * 86400 + 300);
        self::assertSame([], $this->open());
        self::assertCount(2, $this->sentWithdrawals());
    }

    public function testAWithdrawalThatCoversNothingEndsWithAClearedKey(): void
    {
        $this->forum->platform()->withdraw(ReportSender::ALL, '', self::fingerprint(), self::GATEWAY, TIME_NOW);
        $this->forum->set(['minos_api_key' => '']);
        $this->runTask(TIME_NOW + 60);
        self::assertSame([], $this->open());
        self::assertStringNotContainsString('ycofani', $this->notice());
        self::assertContains(['withdraw_void', ''], $this->events());
    }

    /**
     * @dataProvider unconfirmed
     */
    public function testAGatewayThatDoesNotConfirmNeverStopsTheUninstallAndIsLoud($answer): void
    {
        $this->relayedText();
        $this->gateway->withdrawals = [$answer];
        $this->uninstall(true);
        self::assertFalse(minos_is_installed());
        self::assertStringContainsString('uninstalled successfully. UWAGA: brama nie potwierdziła wycofania zgody',
            (string)$this->forum->lang->success_plugin_uninstalled);
        self::assertContains(['withdraw_left', ''], $this->events(), 'in the log that was kept');
        self::assertSame([['wszystkie', '']], $this->open(), 'and with the tables: a later install finishes it');

        $this->forum->install([], $this->gateway);
        $this->runTask(time() + ReportSender::STALE_S);
        self::assertSame([], $this->open());
        self::assertSame('0', $this->forum->platform()->storedSetting(Settings::REPORT_CONSENT), 'the consent is not back');
    }

    /** MyBB calls `minos_deactivate()` on the request that only asks, too. */
    public function testAskingAboutTheUninstallChangesNothing(): void
    {
        $this->relayedText();
        $this->forum->mybb->input = ['uninstall' => '1'];
        minos_deactivate();
        try {
            minos_uninstall();
            self::fail('the first request must ask');
        } catch (PageEnded $asked) {
            self::assertStringContainsString('najwyżej 10 sekund', $this->forum->page->confirms[0]['message']);
        }
        self::assertSame([[], '1'], [$this->sentWithdrawals(), (string)$this->task()['enabled']], 'the task still runs');
        self::assertNull($this->forum->platform()->state(Task::SWITCHED_OFF));
        self::assertNull($this->forum->platform()->state(Installer::LEAVING));
    }

    /** MyBB reads an array as no `uninstall`, and deactivates the plugin: so does the plugin. */
    public function testAnArrayInPlaceOfTheUninstallQuestionIsADeactivation(): void
    {
        $this->relayedText();
        $this->forum->mybb->input = ['uninstall' => ['1']];
        minos_deactivate();
        self::assertSame('0', (string)$this->task()['enabled']);
        self::assertSame([['wszystkie' => true]], $this->sentWithdrawals());
    }

    public function testUninstallingAPluginThatNeverHadAKeySendsNothing(): void
    {
        $this->forum->set(['minos_api_key' => '']);
        $this->uninstall();
        self::assertSame([], $this->gateway->requests);
        self::assertStringNotContainsString('UWAGA', (string)$this->forum->lang->success_plugin_uninstalled);
    }

    // ---------------------------------------------------------------- helpers

    /** A reported post whose text is at the review. */
    private function relayedText(string $message = 'Tekst przekazany.'): int
    {
        $this->consent();
        $pid = $this->reported($message);
        $this->runTask();
        self::assertNotSame([], $this->forum->platform()->relayed(), 'the guard: the text was relayed');
        return $pid;
    }

    /** The uninstall, answered: MyBB deactivates first, in the same request. */
    private function uninstall(bool $keepTables = false): void
    {
        $this->forum->lang->success_plugin_uninstalled = 'The selected plugin has been uninstalled successfully.';
        $this->forum->mybb->request_method = 'post';
        $this->forum->mybb->input = ['uninstall' => '1'] + ($keepTables ? ['no' => 'Nie'] : []);
        minos_deactivate();
        minos_uninstall();
        $this->forum->mybb->input = [];
        $this->forum->mybb->request_method = 'get';
    }

    private function takesANewKey(): void
    {
        $this->saveSettings([], ['minos_api_key' => self::OTHER_KEY]);
        self::assertSame(self::OTHER_KEY, $this->forum->mybb->settings['minos_api_key']);
    }

    private function refusesANewKey(): void
    {
        $this->saveSettings([], ['minos_api_key' => self::OTHER_KEY]);
        self::assertSame(Forum::KEY, $this->forum->mybb->settings['minos_api_key']);
    }

    /** Whether a key with a text at the gateway that is set would be locked. */
    private function locked(string $key): bool
    {
        $this->forum->platform()->markRelayed(self::fingerprint($key), self::GATEWAY, 1, TIME_NOW);
        return ReportSender::keyIsLocked($this->forum->platform(), self::fingerprint($key));
    }

    /** @return array<int,array{0:string,1:string}> The address and the key of each request. */
    private function whereTo(): array
    {
        return array_map(static function (array $request): array {
            return [$request['url'], $request['key']];
        }, $this->gateway->requests);
    }

    /** Told on every page for 30 days: the withdrawal of a text ended with no confirmation. */
    private function saysItEnded(string $code, int $at): void
    {
        $state = $this->forum->platform()->state(ReportSender::WITHDRAW_ENDED);
        self::assertSame(['kod' => $code, 'at' => $at], $state);
        self::assertStringContainsString('zakończyło się bez potwierdzenia (' . date('Y-m-d H:i', $at) . ', kod: ' . $code . '): ',
            $this->notice());
        self::assertStringNotContainsString('minos_withdraw_ended', $this->notice());
        $this->forum->platform()->setState(ReportSender::WITHDRAW_ENDED, ['at' => time() - 30 * 86400 - 60] + $state);
        self::assertSame('', $this->notice());
    }

    private function notice(): string
    {
        return (string)$this->forum->plugin->admin->notice();
    }

    private function page(): string
    {
        return $this->forum->plugin->admin->page();
    }

    /** The plugin's ACP page, loaded as MyBB loads it. */
    private function loadPage(): string
    {
        $this->forum->page->active_module = 'tools';
        $this->forum->page->active_action = Admin::ACTION;
        $this->forum->page->extra_messages = [];
        ob_start();
        try {
            minos_hook_admin_load();
        } catch (PageEnded $ended) {
            return (string)ob_get_clean();
        }
        self::fail('the page ends the request');
    }

    /** @return array<string,mixed> */
    private function task(): array
    {
        return (array)$this->forum->db->fetch_array($this->forum->db->simple_select('tasks', '*', "file='minos'"));
    }
}
