<?php

declare(strict_types=1);

namespace Minos\MyBB\Tests\Plugin;

use Minos\MyBB\Gateway;
use Minos\MyBB\ReportSender;
use Minos\MyBB\Settings;
use Minos\MyBB\Status;
use Minos\MyBB\Submitter;
use Minos\MyBB\Task;
use Minos\MyBB\Tests\Support\Forum;
use Minos\MyBB\Tests\Support\RecordingTransport;
use Minos\MyBB\Tests\Support\ReportTestCase;
use Minos\MyBB\Tests\Support\ReportTransport;
use Moderation;

/**
 * Shared rules R2–R5: what a report carries when it is sent, the consent read at that moment,
 * what each answer means, and that no other process of the forum makes a run send a report
 * twice, or a text that was withdrawn.
 */
final class ReportSenderTest extends ReportTestCase
{
    public function testWithoutTheConsentTheRequestCarriesLabelsOnly(): void
    {
        $pid = $this->reported('Tekst, którego nie wolno wysłać.');
        $this->runTask();

        self::assertSame([[
            'id' => 'mybb:' . $pid, 'wersja' => self::VERSION,
            'zwrocona' => ['kwalifikacja' => 'zablokowane', 'kategoria' => 'spam'],
            'poprawna' => ['kwalifikacja' => 'bezpieczne', 'kategoria' => null],
            'profil' => 'forum_adult',
        ]], $this->sentReports());
        $request = end($this->gateway->requests);
        self::assertSame([Forum::KEY, 10], [$request['key'], $request['timeout']]);
        self::assertSame(['sent', 'bez_tresci'], [$this->reports()[0]['status'], $this->reports()[0]['outcome']]);
        self::assertSame([], $this->forum->platform()->relayed());
    }

    public function testAVerdictWithoutAVersionOrACategoryGoesWithNulls(): void
    {
        $pid = $this->assessed('zablokowane', 'Wpis.', ['wersja' => null]);
        $this->moderate()->approve_posts([$pid]);
        $this->runTask();
        self::assertNull($this->sentReports()[0]['wersja']);
        self::assertSame(['kwalifikacja' => 'zablokowane', 'kategoria' => null], $this->sentReports()[0]['zwrocona']);
    }

    public function testWithTheConsentTheAssessedTextGoesAndIsNotKept(): void
    {
        $this->consent();
        $this->reported("Tekst „za zgodą”:\nzażółć gęślą jaźń.");
        $this->runTask();

        $sent = $this->sentReports()[0];
        self::assertSame([true, "Tekst „za zgodą”:\nzażółć gęślą jaźń."], [$sent['zgoda'], $sent['tekst']]);
        self::assertStringNotContainsString('zażółć', $this->stored());
        self::assertSame([self::relayedAt(TIME_NOW)], array_values($this->forum->platform()->relayed()));
        self::assertStringNotContainsString(Forum::KEY, $this->stored());
    }

    /** Withdrawn in the database since the decision, whatever this request loaded when it began. */
    public function testTheConsentIsReadFromTheDatabaseWhenTheReportIsSent(): void
    {
        $this->consent();
        $this->reported('Tekst wycofany w ostatniej chwili.');
        $this->forum->db->beforeNextWrite("SET status='sending'", function (): void {
            $this->forum->pdo->exec("UPDATE mybb_settings SET value='0' WHERE name='minos_report_consent'");
        });
        $this->runTask();

        self::assertTrue((new Settings($this->forum->mybb->settings))->reportConsent(), 'the guard: what was loaded says yes');
        self::assertCount(1, $this->sentReports());
        self::assertArrayNotHasKey('tekst', $this->sentReports()[0]);
        self::assertArrayNotHasKey('zgoda', $this->sentReports()[0]);
        self::assertSame([], $this->forum->platform()->relayed());
        self::assertStringNotContainsString('Tekst wycofany', $this->stored());
    }

    public function testATextThatIsNotTheOneAssessedNeverGoes(): void
    {
        $this->consent();
        $this->reported('Tekst oceniony.');
        $this->forum->pdo->exec("UPDATE mybb_minos_reports SET assessed_text='Inny tekst.'");
        $this->runTask();
        self::assertArrayNotHasKey('tekst', $this->sentReports()[0]);
    }

    /**
     * @dataProvider outcomes
     */
    public function testA200IsFinalAndOnlyARefusedTextIsTold(string $outcome, bool $atTheReview, bool $told): void
    {
        $this->consent();
        $this->reported();
        $this->gateway->reports = [ReportTransport::counted($outcome)];
        $this->runTask();
        $this->runTask(TIME_NOW + 86400);

        self::assertCount(1, $this->sentReports(), 'never again');
        self::assertSame($outcome, $this->reports()[0]['outcome']);
        self::assertSame($atTheReview, $this->forum->platform()->relayed() !== [], 'whether there is a text to withdraw');
        self::assertSame($told ? [['text_lost', 'odrzucone']] : [], $this->events());
        self::assertSame($told, strpos($this->consentRow(), 'przepadł') !== false, 'beside the consent');
        self::assertSame($told, strpos($this->forum->plugin->admin->page(TIME_NOW), 'przepadł') !== false, 'on the page');
        self::assertNull($this->forum->plugin->admin->notice(TIME_NOW));
    }

    /** @return array<string,array{0:string,1:bool,2:bool}> */
    public function outcomes(): array
    {
        return ['relayed' => ['przekazane', true, false], 'the relay is off' => ['wylaczone', false, false],
            'no text' => ['bez_tresci', false, false], 'the review refused it' => ['odrzucone', false, true]];
    }

    /**
     * @dataProvider answersToWaitFor
     */
    public function testAnAnswerThatDidNotCountKeepsTheSameReport(array $answer, string $code, int $waitS): void
    {
        $this->consent();
        $this->reported('Ten sam tekst.');
        $this->gateway->reports = [$answer];
        $this->runTask();
        self::assertSame(['queued', $code, TIME_NOW + $waitS],
            [$this->reports()[0]['status'], $this->reports()[0]['error_code'], (int)$this->reports()[0]['retry_at']]);
        self::assertSame([['report_retry', $code]], $this->events());
        self::assertNull($this->forum->platform()->state(Submitter::PAUSE), 'the assessments are not paused');
        self::assertSame(Forum::KEY, $this->forum->mybb->settings['minos_api_key'], 'the key stays');

        $this->runTask(TIME_NOW + $waitS - 1);
        self::assertCount(1, $this->sentReports(), 'not before the wait ends');
        $this->runTask(TIME_NOW + $waitS);
        self::assertCount(2, $this->sentReports());
        self::assertSame($this->sentReports()[0], $this->sentReports()[1], 'the same report');
        self::assertSame('sent', $this->reports()[0]['status']);
    }

    /** @return array<string,array{0:array{status:int,body:string},1:string,2:int}> */
    public function answersToWaitFor(): array
    {
        return [
            'the pool is spent'       => [RecordingTransport::refused(429, 'limit_zgloszen_klucza', 600), 'limit_zgloszen_klucza', 600],
            'the relay failed'        => [RecordingTransport::refused(502, 'przekazanie_nieudane'), 'przekazanie_nieudane', 60],
            'the counters failed'     => [RecordingTransport::refused(503, 'licznik_niedostepny', 30), 'licznik_niedostepny', 30],
            'the key store: restored' => [RecordingTransport::refused(503, 'klucz_odtwarzany', 300), 'klucz_odtwarzany', 300],
            'the key store: not reconciled' => [RecordingTransport::refused(503, 'magazyn_kluczy_nieuzgodniony', 300), 'magazyn_kluczy_nieuzgodniony', 300],
            'the key store: down'     => [RecordingTransport::refused(503, 'magazyn_niedostepny', 30), 'magazyn_niedostepny', 30],
            'another 5xx'             => [['status' => 500, 'body' => ''], 'http_500', 60],
            'a request timeout'       => [['status' => 408, 'body' => ''], 'http_408', 60],
            'another 2xx'             => [['status' => 204, 'body' => ''], 'http_204', 60],
            'no answer'               => [ReportTransport::silence(), 'siec', 60],
            'a wait too long'         => [RecordingTransport::refused(429, 'limit_zgloszen_klucza', 9999999999), 'limit_zgloszen_klucza', 86400],
        ];
    }

    public function testThePauseDoublesUpToAnHourAndTheReportIsForgottenAfterThirtyDays(): void
    {
        $this->consent();
        $this->reported('Tekst, który nie dotarł.');
        $this->gateway->reports = array_fill(0, 1000, RecordingTransport::refused(502, 'przekazanie_nieudane'));
        $now = TIME_NOW;
        $pauses = [];
        for ($i = 0; $i < 8; $i++) {
            $this->runTask($now);
            $next = (int)$this->reports()[0]['retry_at'];
            $pauses[] = $next - $now;
            $now = $next;
        }
        self::assertSame([60, 120, 240, 480, 960, 1920, 3600, 3600], $pauses);
        self::assertCount(1, $this->events(), 'logged once for the reason');
        $this->runTask(TIME_NOW + 30 * 86400);
        self::assertCount(1, $this->reports());
        $this->runTask(TIME_NOW + 30 * 86400 + 1);
        self::assertSame([], $this->reports(), 'the text with it');
        self::assertStringNotContainsString('nie dotarł', $this->stored());
    }

    public function testARunStopsAtTheFirstAnswerThatAsksToWait(): void
    {
        $this->reported('Pierwszy.');
        $this->reported('Drugi.');
        $this->gateway->reports = [RecordingTransport::refused(429, 'limit_zgloszen_klucza', 600)];
        $this->runTask();
        self::assertCount(1, $this->sentReports());
    }

    /**
     * @dataProvider refusals
     */
    public function testAnyOtherRefusalIsToldAndNeverResent(int $status, string $code): void
    {
        $this->consent();
        $this->reported();
        $this->reported('Następny.');
        $this->gateway->reports = [RecordingTransport::refused($status, $code)];
        $this->gateway->during = [function () use ($code): void {
            self::assertNull($this->forum->plugin->admin->notice(TIME_NOW), $code);
        }, function () use ($code): void {
            self::assertStringContainsString('kod: ' . $code, (string)$this->forum->plugin->admin->notice(TIME_NOW));
        }];
        $this->runTask();
        self::assertSame(['refused', $code, ''],
            [$this->reports()[0]['status'], $this->reports()[0]['error_code'], $this->reports()[0]['assessed_text']]);
        self::assertSame([['report_refused', $code]], $this->events());
        self::assertSame('sent', $this->reports()[1]['status'], 'the others go on');
        self::assertNull($this->forum->plugin->admin->notice(TIME_NOW), 'the next one taken clears the notice');
        $this->runTask(TIME_NOW + 86400);
        self::assertCount(2, $this->sentReports());
    }

    /** @return array<string,array{0:int,1:string}> */
    public function refusals(): array
    {
        return ['an unknown key' => [401, 'brak_klucza'], 'a profile not allowed' => [403, 'profil_niedozwolony'],
            'no difference' => [400, 'brak_roznicy']];
    }

    public function testSwitchedOffAReportWaitsAndIsForgottenAfterThirtyDays(): void
    {
        $this->reported();
        $this->forum->set(['minos_enabled' => '0']);
        $this->runTask(TIME_NOW + 3600);
        self::assertSame([[], 'queued'], [$this->sentReports(), $this->reports()[0]['status']]);
        $this->runTask(TIME_NOW + 30 * 86400 + 1);
        self::assertSame([], $this->reports());
    }

    /** Switched on, but its settings cannot send anything: the reports wait as the posts do. */
    public function testWithoutAUsableConfigurationAReportWaits(): void
    {
        $this->reported();
        $this->forum->set(['minos_gateway_url' => 'http://forum.example']);
        $this->runTask();
        $this->forum->set(['minos_gateway_url' => Settings::DEFAULT_GATEWAY_URL, 'minos_profile' => 'nieznany']);
        $this->runTask();
        self::assertSame([[], 'queued'], [$this->sentReports(), $this->reports()[0]['status']]);
    }

    /** Shared rule F6. The request may have left: the text counts as relayed. */
    public function testAReportThatThrowsStopsNoOtherAndIsLoggedByStepOnly(): void
    {
        $this->consent();
        $first = $this->reported('Pierwszy.');
        $this->reported('Drugi.');
        $this->gateway->reports = [new \RuntimeException(Moderation::SECRET_TEXT)];
        $this->runTask();

        self::assertSame(['sending', 'sent'], array_column($this->reports(), 'status'));
        self::assertSame([['error', 'report']], $this->events());
        self::assertSame($first, (int)$this->logEntries()[0]['pid']);
        self::assertStringNotContainsString(Moderation::SECRET_TEXT, $this->stored());
        self::assertGreaterThan(0, (int)$this->reports()[0]['text_at']);
    }

    /** A process that died with its request: the same report again, once it cannot be alive. */
    public function testAReportLeftOnItsWayIsSentAgain(): void
    {
        $this->reported();
        $rid = (int)$this->reports()[0]['rid'];
        self::assertTrue($this->forum->platform()->claimReport($rid, TIME_NOW, TIME_NOW - ReportSender::STALE_S));
        $this->runTask(TIME_NOW + ReportSender::STALE_S);
        self::assertSame([], $this->sentReports(), 'it may still be on its way');
        $this->runTask(TIME_NOW + ReportSender::STALE_S + 1);
        self::assertCount(1, $this->sentReports());
        self::assertSame('sent', $this->reports()[0]['status']);
    }

    /** Two runs at once: each report goes once (shared rule R5). */
    public function testOverlappingRunsSendEachReportOnce(): void
    {
        $pids = [$this->reported('Raz.'), $this->reported('Dwa.'), $this->reported('Trzy.')];
        $other = $this->otherProcess();
        $this->gateway->during = [function () use ($other): void {
            $other['sender']->run(new Settings($this->forum->mybb->settings), TIME_NOW);
        }];
        $this->runTask();

        self::assertSame(['mybb:' . $pids[0]], array_column($this->sentReports(), 'id'));
        self::assertSame(['mybb:' . $pids[1], 'mybb:' . $pids[2]], array_column($other['gateway']->sentTo(Gateway::REPORT_PATH), 'id'));
        self::assertSame(['sent', 'sent', 'sent'], array_column($this->reports(), 'status'));
    }

    /** The same moment for both: they read the same due row, and one takes it. */
    public function testOfTwoRunsThatReadTheSameRowOneSendsIt(): void
    {
        $this->reported();
        $this->forum->db->beforeNextWrite("SET status='sending'", function (): void {
            $this->otherProcess()['sender']->run(new Settings($this->forum->mybb->settings), TIME_NOW);
        });
        $this->runTask();
        self::assertSame([], $this->sentReports(), 'the other run took it');
        self::assertSame(['sent', '1'], [$this->reports()[0]['status'], (string)$this->reports()[0]['attempts']]);
    }

    /**
     * MyBB's task lock ends after 300 seconds, however long a run takes. What the first run did
     * before its reports, or MyBB before the run, does not make its request look dead.
     *
     * @dataProvider slowBeginnings
     */
    public function testASlowBeginningDoesNotLetAnotherRunSendTheSameReport(bool $insideTheRun): void
    {
        $this->reported();
        $this->as(self::UID);
        $waiting = $this->heldReply('Czeka na ponowienie.');
        $this->forum->platform()->updatePending($waiting, ['status' => Status::RETRY, 'retry_at' => 0]);
        $this->gateway->requests = [];
        $other = $this->otherProcess();
        $this->forum->clock = TIME_NOW + ($insideTheRun ? 0 : 290);
        $this->gateway->during = [function () use ($insideTheRun): void {
            $this->forum->clock += $insideTheRun ? 290 : 0;
        }, function () use ($other): void {
            $other['sender']->run(new Settings($this->forum->mybb->settings), TIME_NOW + 301);
        }];
        task_minos(['tid' => 1]);

        self::assertSame([Gateway::PATH, Gateway::REPORT_PATH], array_column($this->gateway->requests, 'path'), 'the guard');
        self::assertSame([], $other['gateway']->requests);
        self::assertSame((string)(TIME_NOW + 290), (string)$this->reports()[0]['started_at']);
    }

    /** @return array<string,array{0:bool}> */
    public function slowBeginnings(): array
    {
        return ['a slow step of the run' => [true], 'other tasks of the same request' => [false]];
    }

    /** A row another process deleted while its request was on its way is not written again. */
    public function testAReportDeletedMeanwhileDoesNotComeBack(): void
    {
        $this->reported('Pierwszy.');
        $this->reported('Drugi.');
        $this->gateway->reports = [ReportTransport::silence()];
        $this->gateway->during = [function (): void {
            $this->forum->pdo->exec('DELETE FROM mybb_minos_reports');
        }];
        $this->runTask();
        self::assertSame([], $this->reports());
        self::assertCount(1, $this->sentReports());
    }

    /** The plugin is deactivated during a run: nothing more is sent, no text leaves after it. */
    public function testADeactivationDuringARunStopsItAndNoTextFollowsTheWithdrawal(): void
    {
        $this->reported('Pierwszy, bez tekstu.');
        $this->consent();
        $this->reported('Drugi, z tekstem.');
        $other = $this->otherProcess();
        $this->gateway->during = [static function () use ($other): void {
            $other['installer']->deactivate(TIME_NOW);
        }];
        $this->runTask();

        self::assertCount(1, $this->sentReports());
        self::assertSame([['wszystkie' => true]], array_values($other['gateway']->sentTo(Gateway::WITHDRAWAL_PATH)));
        self::assertStringNotContainsString('z tekstem', $this->stored());
        self::assertSame([], $this->forum->platform()->relayed());
        self::assertSame(['queued', '0'], [$this->reports()[1]['status'], (string)$this->reports()[1]['attempts']],
            'it waits for the next activation');
    }

    /** The same when another run, which had found the plugin on, clears the mark of F9 after it. */
    public function testADeactivationStopsARunThoughAnotherClearedTheSwitchedOffMark(): void
    {
        $this->reported('Pierwszy, bez tekstu.');
        $this->consent();
        $this->reported('Drugi, z tekstem.');
        $other = $this->otherProcess();
        $this->gateway->during = [static function () use ($other): void {
            $other['installer']->deactivate(TIME_NOW);
            $other['platform']->setState(Task::SWITCHED_OFF, null);
        }];
        $this->runTask();
        self::assertCount(1, $this->sentReports());
        self::assertSame('queued', $this->reports()[1]['status']);
    }

    /** Switched off in the settings during a run: the reports not sent yet wait (F3). */
    public function testSwitchedOffDuringARunTheRestWaits(): void
    {
        $this->reported('Pierwszy.');
        $this->reported('Drugi.');
        $this->gateway->during = [function (): void {
            $this->forum->pdo->exec("UPDATE mybb_settings SET value='0' WHERE name='minos_enabled'");
        }];
        $this->runTask();
        self::assertCount(1, $this->sentReports());
        self::assertSame(['sent', 'queued'], array_column($this->reports(), 'status'));
    }

    /**
     * The key or the address is replaced while a report without a text is on its way (nothing was
     * relayed, so the settings page allows it): no text leaves under the old one.
     *
     * @dataProvider replacements
     */
    public function testAKeyOrAnAddressReplacedDuringARunStopsIt(array $settings, array $secrets, string $key): void
    {
        $this->reported('Pierwszy, bez tekstu.');
        $this->consent();
        $this->reported('Drugi, z tekstem.');
        $this->gateway->requests = [];
        $this->gateway->during = [function () use ($settings, $secrets): void {
            $this->saveSettings($settings, $secrets);
        }];
        $this->runTask();
        self::assertCount(1, $this->gateway->requests);
        self::assertSame([], $this->forum->platform()->relayed());
        self::assertSame(['queued', '0', '0'], [$this->reports()[1]['status'], (string)$this->reports()[1]['attempts'],
            (string)$this->reports()[1]['text_out']]);

        $this->runTask(TIME_NOW + 300);
        self::assertSame([$key, 'Drugi, z tekstem.'], [$this->gateway->requests[1]['key'], $this->sentReports()[1]['tekst']],
            'the next run sends it');
        self::assertSame([hash('sha256', $key)], array_column($this->forum->platform()->relayed(), 'key_fp'));
    }

    /** @return array<string,array{0:array<string,string>,1:array<string,string>,2:string}> */
    public function replacements(): array
    {
        return [
            'the key'     => [[], ['minos_api_key' => 'wgb2b_nowy_klucz_000000000000'], 'wgb2b_nowy_klucz_000000000000'],
            'the address' => [['minos_gateway_url' => 'https://nowa-brama.example'], [], Forum::KEY],
        ];
    }

    /** The consent goes off and on again during a run: the text it deleted stays deleted. */
    public function testATextWithdrawnDuringARunIsNotSentThoughTheConsentIsOnAgain(): void
    {
        $this->reported('Pierwszy, bez tekstu.');
        $this->consent();
        $this->reported('Drugi, z tekstem.');
        $other = $this->otherProcess();
        $this->gateway->during = [function () use ($other): void {
            $this->forum->mybb->input = ['upsetting' => [Settings::REPORT_CONSENT => '0']];
            $other['consent']->beforeSettingsSaved(TIME_NOW);
        }];
        $this->runTask();

        self::assertCount(2, $this->sentReports());
        self::assertArrayNotHasKey('tekst', $this->sentReports()[1]);
        $this->runTask();
        self::assertSame([['wszystkie' => true]], $this->sentWithdrawals(), 'and the withdrawal goes');
    }

    /** A run may take minutes: waits and marks count from the moment, not from its beginning. */
    public function testTheTimeOfAnAnswerIsTheTimeItCame(): void
    {
        $this->consent();
        $this->reported('Pierwszy.');
        $this->reported('Drugi.');
        $this->gateway->reports = [ReportTransport::counted('przekazane'), RecordingTransport::refused(429, 'limit_zgloszen_klucza', 600)];
        $this->gateway->during = [function (): void {
            $this->forum->clock += 8;
        }, function (): void {
            $this->forum->clock += 2;
        }];
        $this->runTask();
        self::assertSame([TIME_NOW + 8, TIME_NOW + 610], [(int)$this->reports()[1]['started_at'], (int)$this->reports()[1]['retry_at']]);
    }

    /** With no answer the text may be at the review: it counts as relayed. */
    public function testATextWithoutAnAnswerCountsAsRelayedAndIsWithdrawn(): void
    {
        $this->consent();
        $this->reported('Tekst bez odpowiedzi.');
        $this->gateway->reports = [ReportTransport::silence()];
        $this->runTask();
        self::assertSame([self::fingerprint()], array_column($this->forum->platform()->relayed(), 'key_fp'));
        self::assertGreaterThan(0, (int)$this->reports()[0]['text_at'], 'and one person may ask for it');
        self::assertTrue(ReportSender::keyIsLocked($this->forum->platform(), self::fingerprint()));

        $this->saveSettings([Settings::REPORT_CONSENT => '0']);
        $this->runTask(time());
        self::assertSame([['wszystkie' => true]], $this->sentWithdrawals());
        self::assertSame([], $this->forum->platform()->relayed());
    }

    /** A refusal relayed nothing, but an earlier try of the same report may have. */
    public function testARefusalAfterATryWithoutAnAnswerForgetsNothing(): void
    {
        $this->consent();
        $this->reported();
        $this->gateway->reports = [ReportTransport::silence(), RecordingTransport::refused(401, 'brak_klucza')];
        $this->runTask();
        $before = [$this->forum->platform()->relayed(), $this->reports()[0]['text_at'], $this->reports()[0]['key_fp']];
        $this->runTask(TIME_NOW + 60);
        self::assertSame('refused', $this->reports()[0]['status']);
        self::assertSame($before, [$this->forum->platform()->relayed(), $this->reports()[0]['text_at'], $this->reports()[0]['key_fp']]);
        self::assertNotSame([], $before[0]);
    }

    /** A `4xx` of something in front of the gateway proves nothing about the text. */
    public function testARefusalThatIsNotTheGatewaysCountsTheTextAsRelayed(): void
    {
        $this->consent();
        $this->reported();
        $this->gateway->reports = [['status' => 403, 'body' => '<html>Forbidden</html>']];
        $this->runTask();
        self::assertSame('refused', $this->reports()[0]['status']);
        self::assertNotSame([], $this->forum->platform()->relayed());
    }

    public function testManyTextsLeaveOneRecordOfTheKey(): void
    {
        $this->consent();
        $this->reported('Raz.');
        $this->runTask(TIME_NOW);
        $this->reported('Dwa.');
        $this->runTask(TIME_NOW + 300);
        self::assertSame(1, (int)$this->forum->pdo->query('SELECT COUNT(*) FROM mybb_minos_relayed')->fetchColumn());
        self::assertSame([self::relayedAt(TIME_NOW + 300)], array_values($this->forum->platform()->relayed()));
    }

    /** The consent's row on the settings page, as the hook leaves it. */
    private function consentRow(): string
    {
        $description = 'Opis';
        $options = ['id' => 'row_setting_' . Settings::REPORT_CONSENT];
        $args = ['description' => &$description, 'row_options' => &$options];
        $GLOBALS['plugins']->run_hooks('admin_formcontainer_output_row', $args);
        return $description;
    }
}
