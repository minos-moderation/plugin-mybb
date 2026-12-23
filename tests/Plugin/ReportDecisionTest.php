<?php

declare(strict_types=1);

namespace Minos\MyBB\Tests\Plugin;

use Minos\MyBB\Tests\Support\ReportTestCase;
use Moderation;

/**
 * Shared rules R1, R2 and R5: which decisions about a post are reported, what a report holds,
 * and that a decision is reported once.
 */
final class ReportDecisionTest extends ReportTestCase
{
    public function testAModeratorApprovingABlockedPostIsReportedWithTheVerdictsLabels(): void
    {
        $pid = $this->assessed('zablokowane', 'Zwykła odpowiedź.', ['kategorie' => ['spam', 'oszustwo']]);
        $this->moderate()->approve_posts([$pid]);

        self::assertCount(1, $this->reports());
        $report = $this->reports()[0];
        self::assertSame(['mybb:' . $pid, self::VERSION, 'zablokowane', 'oszustwo', 'bezpieczne', 'forum_adult', '', 'queued'],
            [$report['item_id'], $report['wersja'], $report['from_label'], $report['from_category'], $report['to_label'],
                $report['profile'], $report['assessed_text'], $report['status']], 'the first category of the sorted list');
        self::assertSame([], $this->sentReports(), 'the moderator does not wait for the gateway');
    }

    public function testEveryWayToRestoreABlockedPostIsOneReport(): void
    {
        $this->forum->set(['minos_blocked' => 'soft-delete']);
        $deleted = $this->assessed('zablokowane');
        self::assertSame(-1, (int)$this->forum->post($deleted)['visible']);
        $this->moderate()->restore_posts([$deleted]);
        self::assertCount(1, $this->reports());

        [$tid, $first] = $this->assessedThread('zablokowane');
        $this->moderate()->restore_threads([$tid]);
        self::assertCount(2, $this->reports());

        $this->forum->set(['minos_blocked' => 'queue']);
        [$tid, $second] = $this->assessedThread('zablokowane');
        $this->moderate()->approve_threads([$tid]);
        // The ModCP's queue of posts approves a first post, which approves its thread.
        [, $third] = $this->assessedThread('zablokowane');
        $this->moderate()->approve_posts([$third]);
        self::assertSame([$deleted, $first, $second, $third], array_map('intval', array_column($this->reports(), 'pid')));
    }

    /**
     * @dataProvider waysToHide
     */
    public function testEveryWayToHideAPostTheGatewayLetThroughIsOneReport(string $method): void
    {
        [$tid, $first] = $this->assessedThread('bezpieczne');
        $reply = $this->assessed('bezpieczne');
        $id = strpos($method, 'thread') !== false ? $tid : $reply;

        $this->moderate()->{$method}(strpos($method, 'delete_') === 0 ? $id : [$id]);

        self::assertCount(1, $this->reports());
        $report = $this->reports()[0];
        self::assertSame([$id === $tid ? $first : $reply, 'bezpieczne', '', 'zablokowane'],
            [(int)$report['pid'], $report['from_label'], $report['from_category'], $report['to_label']]);
    }

    /** @return array<string,array{0:string}> */
    public function waysToHide(): array
    {
        return ['unapproved' => ['unapprove_posts'], 'soft-deleted' => ['soft_delete_posts'], 'deleted' => ['delete_post'],
            'thread unapproved' => ['unapprove_threads'], 'thread soft-deleted' => ['soft_delete_threads'],
            'thread deleted' => ['delete_thread']];
    }

    public function testACensoredPostAModeratorRejectsIsReported(): void
    {
        $this->forum->set(['minos_censored' => 'queue']);
        $pid = $this->assessed('ocenzurowane', 'jakiś głupi wpis', ['ocenzurowany' => 'jakiś █████ wpis']);
        $this->moderate()->delete_post($pid);
        self::assertSame([['ocenzurowane', 'zablokowane']], array_map(static function (array $report): array {
            return [$report['from_label'], $report['to_label']];
        }, $this->reports()));
    }

    public function testOneReportPerDecisionAndAReversalIsANewOne(): void
    {
        $pid = $this->assessed('bezpieczne');
        $this->moderate()->soft_delete_posts([$pid]);
        $this->moderate()->unapprove_posts([$pid]);
        $this->moderate()->soft_delete_posts([$pid]);
        self::assertCount(1, $this->reports(), 'the same decision, whatever way it takes');

        $this->moderate()->restore_posts([$pid]);
        self::assertCount(1, $this->reports(), 'a restored post agrees with the verdict');
        $this->moderate()->soft_delete_posts([$pid]);
        self::assertCount(2, $this->reports(), 'hidden again: a new decision');
        $this->moderate()->delete_post($pid);
        self::assertCount(2, $this->reports(), 'emptying the bin decides nothing');
    }

    public function testADecisionAnotherRequestRecordedMeanwhileIsNotReportedAgain(): void
    {
        $pid = $this->assessed('zablokowane');
        $this->forum->db->beforeNextWrite("SET decided='bezpieczne'", function () use ($pid): void {
            $this->forum->pdo->exec("UPDATE mybb_minos_pending SET decided='bezpieczne' WHERE pid=" . $pid);
        });
        $this->moderate()->approve_posts([$pid]);
        self::assertSame([], $this->reports());
    }

    public function testAReportThatCannotBeStoredIsLoggedByStepAndTheDecisionMayBeReportedLater(): void
    {
        $pid = $this->assessed('zablokowane');
        $this->forum->db->beforeNextWrite('INSERT INTO mybb_minos_reports', static function (): void {
            throw new \RuntimeException(Moderation::SECRET_TEXT);
        });
        $this->moderate()->approve_posts([$pid]);

        self::assertSame(1, (int)$this->forum->post($pid)['visible'], 'the moderator\'s action stands');
        self::assertSame([['error', 'report']], $this->events());
        self::assertSame('', $this->forum->row($pid)['decided']);
        $this->moderate()->unapprove_posts([$pid]);
        $this->moderate()->approve_posts([$pid]);
        self::assertCount(1, $this->reports());
    }

    public function testAPostWithoutAVerdictIsNeverReported(): void
    {
        $waiting = $this->heldReply('Czeka na werdykt.');
        $unassessed = $this->heldReply('Bez oceny.');
        $this->forum->deliver(['id' => 'mybb:' . $unassessed, 'status' => 'nieocenione']);
        $late = $this->heldReply('Po czasie.');
        $this->forum->platform()->updatePending($late, ['accepted_at' => TIME_NOW - 21 * 60]);
        $this->runTask();
        self::assertSame('timeout', $this->forum->row($late)['verdict']);
        $this->forum->set(['minos_enabled' => '0']);
        $foreign = $this->heldReply('Nigdy nie wysłany.');
        $this->forum->set(['minos_enabled' => '1']);

        $this->moderate()->approve_posts([$waiting, $unassessed, $late]);
        $this->moderate()->soft_delete_posts([$waiting, $unassessed, $late, $foreign]);
        self::assertSame([], $this->reports());
    }

    public function testADecisionThatAgreesWithTheVerdictIsNotReported(): void
    {
        $blocked = $this->assessed('zablokowane');
        $this->moderate()->soft_delete_posts([$blocked]);
        $this->forum->set(['minos_censored' => 'queue']);
        $censored = $this->assessed('ocenzurowane', 'jakiś głupi wpis', ['ocenzurowany' => 'jakiś █████ wpis']);
        $this->moderate()->approve_posts([$censored]);
        self::assertSame([], $this->reports());
    }

    public function testNobodyButAModeratorOfTheForumReports(): void
    {
        $pid = $this->assessed('bezpieczne');
        foreach ([0, 12] as $uid) {
            $GLOBALS['minos_test']['moderators'] = [self::MODERATOR, 0]; // whatever MyBB says of nobody
            $this->as($uid);
            (new Moderation())->soft_delete_posts([$pid]);
            (new Moderation())->restore_posts([$pid]);
        }
        self::assertSame([], $this->reports(), 'a guest, a member');

        $GLOBALS['minos_test']['moderators'] = [self::MODERATOR, self::UID];
        $this->as(self::UID);
        (new Moderation())->soft_delete_posts([$pid]);
        self::assertSame([], $this->reports(), 'an author taking their own post down, moderator or not');
    }

    /** The plugin's own steps run in whoever's request: here in a moderator's. */
    public function testThePluginsOwnStepIsNoDecisionEvenInAModeratorsRequest(): void
    {
        $safe = $this->assessed('bezpieczne');
        $blocked = $this->assessed('zablokowane');
        $this->as(self::MODERATOR);
        $platform = $this->forum->plugin->platform;
        $platform->unapprove((array)$platform->post($safe));
        $platform->softDelete((array)$platform->post($safe));
        $platform->approve((array)$platform->post($blocked));
        self::assertSame([], $this->reports());
        self::assertSame('', $this->forum->row($safe)['decided']);

        (new Moderation())->unapprove_posts([$blocked]);
        (new Moderation())->approve_posts([$blocked]);
        self::assertCount(1, $this->reports(), 'the guard ends with the step');
    }

    /** In the ACP only the moderation queue decides about posts. */
    public function testInTheAcpOnlyTheModerationQueueReports(): void
    {
        $pruned = $this->assessed('bezpieczne');
        $this->forum->page->active_module = 'user';
        $this->forum->page->active_action = 'banning';
        $this->moderate()->delete_post($pruned);
        self::assertSame([], $this->reports());

        $pid = $this->assessed('zablokowane');
        $this->forum->page->active_module = 'forum';
        $this->forum->page->active_action = 'management';
        $this->moderate()->approve_posts([$pid]);
        self::assertSame([], $this->reports());
        $this->moderate()->unapprove_posts([$pid]);
        $this->forum->page->active_action = 'moderation_queue';
        $this->moderate()->approve_posts([$pid]);
        self::assertCount(1, $this->reports());
    }

    public function testPostsThatGoWithTheirAuthorAreNoDecisions(): void
    {
        $pid = $this->assessed('bezpieczne');
        [$tid] = $this->assessedThread('bezpieczne');
        $this->as(self::MODERATOR);
        $handler = new class () {
            /** @var string As `UserDataHandler::delete_posts` leaves it. */
            public $delete_uids = '4,7';
        };
        $GLOBALS['plugins']->run_hooks('datahandler_user_delete_posts', $handler);
        (new Moderation())->delete_thread($tid);
        (new Moderation())->delete_post($pid);
        self::assertSame([], $this->reports());
    }

    /** A thread hidden with others' replies is a decision about the thread. */
    public function testAThreadHiddenWithVisibleRepliesIsNoReport(): void
    {
        foreach (['unapprove_threads', 'soft_delete_threads', 'delete_thread'] as $method) {
            [$tid] = $this->assessedThread('bezpieczne');
            $this->forum->set(['minos_enabled' => '0']);
            $this->forum->write(false, 'Odpowiedź w wątku.', ['tid' => $tid]);
            $this->forum->set(['minos_enabled' => '1']);
            $this->moderate()->{$method}($method === 'delete_thread' ? $tid : [$tid]);
        }
        self::assertSame([], $this->reports());
    }

    public function testAPostItsAuthorTookDownIsNotReportedWhenTheBinIsEmptied(): void
    {
        $pid = $this->assessed('bezpieczne');
        [$tid] = $this->assessedThread('bezpieczne');
        $this->as(self::UID);
        (new Moderation())->soft_delete_posts([$pid]);
        (new Moderation())->soft_delete_threads([$tid]);
        $this->moderate()->delete_post($pid);
        $this->moderate()->delete_thread($tid);
        self::assertSame([], $this->reports());
    }

    /** Rule S4a: the verdict of a cut post is about its beginning only. */
    public function testAVerdictOnTheBeginningOfALongPostIsReportedOnlyWhenItBlocked(): void
    {
        $long = str_repeat('Długi wpis. ', 300);
        $this->forum->set(['minos_failure_mode' => 'fail-open']);
        $safe = $this->assessed('bezpieczne', $long);
        $censored = $this->assessed('ocenzurowane', $long, ['ocenzurowany' => '█']);
        $blocked = $this->assessed('zablokowane', $long);
        $this->moderate()->delete_post($safe);
        $this->moderate()->delete_post($censored);
        self::assertSame([], $this->reports());
        $this->moderate()->approve_posts([$blocked]);
        self::assertCount(1, $this->reports());
    }

    public function testSwitchedOffNoDecisionIsTakenUp(): void
    {
        $pid = $this->assessed('zablokowane');
        $this->forum->set(['minos_enabled' => '0']);
        $this->moderate()->approve_posts([$pid]);
        self::assertSame([], $this->reports());
    }

    public function testAnEditStartsAFreshDecisionForTheRevisionTheVerdictWasFor(): void
    {
        $this->as(self::UID);
        $pid = $this->heldReply('Pierwsza wersja.');
        $this->forum->edit($pid, 'Druga wersja.');
        $this->runTask();
        $this->forum->deliver(self::payload($pid, ['id' => 'mybb:' . $pid . '.1', 'kwalifikacja' => 'zablokowane']));
        $this->moderate()->approve_posts([$pid]);
        self::assertSame('mybb:' . $pid . '.1', $this->reports()[0]['item_id']);

        $this->forum->platform()->updatePending($pid, ['status' => 'held', 'verdict' => 'timeout']);
        $this->forum->platform()->revise($pid, TIME_NOW);
        $row = $this->forum->row($pid);
        self::assertSame(['', '', ''], [$row['decided'], $row['wersja'], $row['sent_profile']], 'nothing of the earlier revision');
    }

    public function testTheProfileIsTheOneThePostWasAssessedOn(): void
    {
        $this->forum->set(['minos_profile' => 'forum_teen']);
        $pid = $this->assessed('zablokowane');
        $this->forum->set(['minos_profile' => 'forum_adult']);
        $this->moderate()->approve_posts([$pid]);
        self::assertSame('forum_teen', $this->reports()[0]['profile']);

        $old = $this->assessed('zablokowane');
        $this->forum->platform()->updatePending($old, ['sent_profile' => '']); // sent before the update
        $this->moderate()->approve_posts([$old]);
        self::assertSame('forum_adult', $this->reports()[1]['profile']);
    }

    public function testTheTextIsKeptOnlyWithTheConsentAndOnlyAsItWasAssessed(): void
    {
        $this->reported('Tekst bez zgody.');
        self::assertStringNotContainsString('Tekst bez zgody', $this->stored());

        $this->consent();
        $this->reported('Tekst za zgodą.');
        self::assertSame('Tekst za zgodą.', $this->reports()[1]['assessed_text']);

        $changed = $this->assessed('zablokowane', 'Tekst przed zmianą.');
        $this->forum->edit($changed, 'Tekst po zmianie.');
        $this->moderate()->approve_posts([$changed]);
        self::assertSame(['', 'mybb:' . $changed], [$this->reports()[2]['assessed_text'], $this->reports()[2]['item_id']],
            'a changed text goes without the text');

        $masked = $this->assessed('ocenzurowane', 'jakiś głupi wpis', ['ocenzurowany' => 'jakiś █████ wpis']);
        self::assertSame('jakiś █████ wpis', $this->forum->post($masked)['message']);
        $this->moderate()->soft_delete_posts([$masked]);
        self::assertSame('jakiś głupi wpis', $this->reports()[3]['assessed_text'], 'the original was assessed');

        $deleted = $this->assessed('bezpieczne', 'Usuwany na stałe.');
        $this->moderate()->delete_post($deleted);
        self::assertSame('Usuwany na stałe.', $this->reports()[4]['assessed_text'], 'read before the post goes');
    }

    /** The settings loaded when the request began may be older than a consent withdrawn since. */
    public function testTheConsentIsReadFromTheDatabaseAtTheDecision(): void
    {
        $this->consent();
        $pid = $this->assessed('zablokowane', 'Tekst w trakcie wycofania.');
        $this->forum->pdo->exec("UPDATE mybb_settings SET value='0' WHERE name='minos_report_consent'");
        $this->moderate()->approve_posts([$pid]);
        self::assertStringNotContainsString('Tekst w trakcie', $this->stored());
    }

    public function testAReportHoldsNothingAboutThePeople(): void
    {
        $this->consent();
        $this->reported();
        $columns = array_keys($this->reports()[0]);
        self::assertSame(['rid', 'pid', 'item_id', 'wersja', 'from_label', 'from_category', 'to_label', 'profile',
            'assessed_text', 'text_sha256', 'status', 'outcome', 'error_code', 'attempts', 'created_at', 'started_at',
            'retry_at', 'text_out', 'key_fp', 'text_at', 'gateway'], $columns);
        foreach (['Autor Testowy', 'Konto', 'example.com', '203.0.113.77'] as $personal) {
            self::assertStringNotContainsString($personal, $this->stored());
        }
    }

    /** The files of an update before its activation: the moderator's action goes on. */
    public function testWithoutTheTablesOfTheUpdateNothingIsReportedAndNothingBreaks(): void
    {
        $pid = $this->assessed('zablokowane');
        foreach (['minos_reports', 'minos_withdrawals', 'minos_relayed'] as $table) {
            $this->forum->db->drop_table($table);
        }
        $this->moderate()->approve_posts([$pid]);
        $this->runTask();
        $this->saveSettings(['minos_profile' => 'forum_adult'], ['minos_api_key' => 'wgb2b_inny_klucz_000000']);
        self::assertSame([], $this->events());
        self::assertSame(1, (int)$this->forum->post($pid)['visible']);
        self::assertStringContainsString('aktywuj ponownie', (string)$this->forum->plugin->admin->notice());

        minos_activate();
        self::assertNull($this->forum->plugin->admin->notice());
        $this->moderate()->unapprove_posts([$pid]);
        $this->moderate()->approve_posts([$pid]);
        self::assertCount(1, $this->reports(), 'the activation created the tables');
    }
}
