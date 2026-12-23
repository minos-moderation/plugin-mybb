<?php

declare(strict_types=1);

namespace Minos\MyBB\Tests\Plugin;

use Minos\MyBB\Settings;
use Minos\MyBB\Status;
use Minos\MyBB\Tests\Support\ReportTestCase;

/**
 * This version's files over an earlier version's tables, before the activation that brings them
 * up to date: posts are held, nothing else is done, and the ACP says what to do.
 */
final class UpgradeTest extends ReportTestCase
{
    public function testUntilTheActivationPostsAreHeldAndNothingElseIsDone(): void
    {
        $this->forum->set(['minos_failure_mode' => Settings::FAIL_OPEN]);
        $this->as(self::UID);
        $waiting = $this->heldReply('Czeka na werdykt.');
        $this->forum->platform()->updatePending($waiting, ['accepted_at' => TIME_NOW - 21 * 60]);
        $edited = $this->heldReply('Przed zmianą.');
        $this->earlierTables();
        $this->gateway->requests = [];

        $new = $this->heldReply('Napisany po podmianie plików.');
        $this->forum->edit($edited, 'Po zmianie.');
        self::assertSame(503, $this->forum->deliver(self::payload($waiting)), 'the gateway delivers it again');
        $this->runTask();
        foreach ([$waiting, $edited, $new] as $pid) {
            self::assertSame(0, (int)$this->forum->post($pid)['visible'], 'in the queue, whatever the failure mode');
        }
        self::assertSame([], $this->gateway->requests);
        self::assertNull($this->forum->row($new));
        self::assertSame(Status::PENDING, $this->forum->row($waiting)['status']);
        self::assertStringContainsString('aktywuj ponownie', (string)$this->forum->plugin->admin->notice());
        self::assertNotSame('', $this->forum->plugin->admin->page(), 'the page opens');

        minos_deactivate();
        minos_activate();
        self::assertNull($this->forum->plugin->admin->notice());
        self::assertSame(200, $this->forum->deliver(self::payload($waiting)));
        self::assertSame(1, (int)$this->forum->post($waiting)['visible']);
        self::assertSame(200, $this->forum->deliver(self::payload($edited)));
        self::assertSame(0, (int)$this->forum->post($edited)['visible'], 'a verdict for the text before the edit');
        $this->as(self::UID);
        self::assertNotNull($this->forum->row($this->heldReply('Napisany po aktywacji.')));
    }

    /** The tables of the first published versions: no reports, and no columns for them. */
    private function earlierTables(): void
    {
        foreach (['minos_reports', 'minos_withdrawals', 'minos_relayed'] as $table) {
            $this->forum->db->drop_table($table);
        }
        $this->dropColumns('minos_pending', ['wersja', 'sent_profile', 'decided']);
    }
}
