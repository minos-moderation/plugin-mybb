<?php

declare(strict_types=1);

namespace Minos\MyBB\Tests\Plugin;

use Minos\MyBB\Applier;
use Minos\MyBB\ClaimLost;
use Minos\MyBB\Gateway;
use Minos\MyBB\Plugin;
use Minos\MyBB\Settings;
use Minos\MyBB\Status;
use Minos\MyBB\Task;
use Minos\MyBB\Tests\Support\ReportTestCase;
use Minos\MyBB\Tests\Support\ReportTransport;

/**
 * A row is one step's while its claim is held: the claim is stamped when it is taken, and an
 * outcome is recorded only by the step that still holds it.
 */
final class ClaimTest extends ReportTestCase
{
    /** The run began long before it took the row: the claim is as old as the taking. */
    public function testAClaimTakenLateInALongRunIsNotStale(): void
    {
        $pid = $this->expired();
        $this->forum->clock = TIME_NOW + Task::CLAIM_TTL_S + 60;
        $status = null;
        $this->forum->db->beforeNextWrite("verdict='timeout'", function () use ($pid, &$status): void {
            $this->runInAnotherProcess($this->forum->clock);
            $status = $this->forum->row($pid)['status'];
        });
        $this->runTask(TIME_NOW);
        self::assertSame(Status::APPLYING, $status);
        self::assertSame([['timeout', '']], $this->events(), 'one step decided it');
    }

    /**
     * The step took so long that its claim was given back, and the verdict was applied since:
     * the verdict's outcome stays.
     *
     * @dataProvider verdicts
     */
    public function testAVerdictAppliedAfterAReleaseStays(string $mode, string $verdict, int $visible, string $status): void
    {
        $this->forum->set(['minos_failure_mode' => $mode]);
        $pid = $this->expired();
        $this->forum->db->beforeNextWrite("verdict='timeout'", function () use ($pid, $verdict): void {
            $this->releaseAndDeliver($pid, $verdict);
        });
        $this->runTask();
        $row = $this->forum->row($pid);
        self::assertSame([$status, $verdict], [$row['status'], $row['verdict']]);
        self::assertSame($visible, (int)$this->forum->post($pid)['visible']);
        self::assertSame([], $this->events(), 'no time-out, and no failed step');
        self::assertSame('0', (string)$row['apply_errors']);
    }

    /** @return array<string,array{0:string,1:string,2:int,3:string}> */
    public function verdicts(): array
    {
        return ['published' => ['fail-closed', 'bezpieczne', 1, Status::PUBLISHED],
            'held' => ['fail-closed', 'zablokowane', 0, Status::HELD]];
    }

    /** Released before the step touched the post: it does not touch it any more. */
    public function testAStepThatLostItsClaimLeavesThePostAlone(): void
    {
        $this->forum->set(['minos_failure_mode' => 'fail-open']);
        $pid = $this->expired();
        $platform = $this->forum->platform();
        $row = $this->forum->row($pid);
        self::assertTrue($platform->claimPending($pid));
        $this->releaseAndDeliver($pid, 'zablokowane');
        try {
            (new Applier($platform))->failure($row, Status::REASON_TIMEOUT, new Settings($platform->settings()), TIME_NOW);
            self::fail('the claim is another step\'s');
        } catch (ClaimLost $e) {
            self::assertSame(0, (int)$this->forum->post($pid)['visible']);
        }
        self::assertSame([Status::HELD, 'zablokowane'], [$this->forum->row($pid)['status'], $this->forum->row($pid)['verdict']]);
    }

    /** A delivery that lost its row is not acknowledged: the gateway delivers it again. */
    public function testADeliveryThatLostItsClaimIsDeliveredAgain(): void
    {
        $this->as(self::UID);
        $pid = $this->heldReply('Czeka na werdykt.');
        $this->forum->db->beforeNextWrite("verdict='zablokowane'", function (): void {
            $this->release();
        });
        self::assertSame(503, $this->forum->deliver(self::payload($pid, ['kwalifikacja' => 'zablokowane'])));
        self::assertSame(Status::PENDING, $this->forum->row($pid)['status']);
        self::assertSame(200, $this->forum->deliver(self::payload($pid, ['kwalifikacja' => 'zablokowane'])));
        self::assertSame([Status::HELD, 'zablokowane'], [$this->forum->row($pid)['status'], $this->forum->row($pid)['verdict']]);
    }

    /** A step that throws gives back its own claim, never the one another step holds. */
    public function testAFailedStepLeavesAnotherStepsClaim(): void
    {
        $this->as(self::UID);
        $pid = $this->heldReply('Czeka na werdykt.');
        self::assertTrue($this->forum->platform()->claimPending($pid));
        self::assertSame(1, $this->forum->platform()->countFailure($pid));
        self::assertSame(Status::APPLYING, $this->forum->row($pid)['status']);
    }

    /** Edited after the run listed it: the new revision has only begun to wait. */
    public function testARevisionStartedDuringTheRunIsNotTimedOut(): void
    {
        $pid = $this->expired();
        $this->forum->db->beforeNextWrite("claimed_from='pending'", function () use ($pid): void {
            self::assertTrue($this->forum->platform()->revise($pid, TIME_NOW));
        });
        $this->runTask();
        self::assertSame('1', (string)$this->forum->row($pid)['rev'], 'the guard: the edit came first');
        self::assertNotSame(Status::REASON_TIMEOUT, $this->forum->row($pid)['verdict']);
        self::assertSame([], $this->events());
    }

    /** A post whose verdict did not come in time. */
    private function expired(): int
    {
        $this->as(self::UID);
        $pid = $this->heldReply('Czeka na werdykt.');
        $this->forum->platform()->updatePending($pid, ['accepted_at' => TIME_NOW - 21 * 60]);
        return $pid;
    }

    /** What the next run does once a claim is old. */
    private function release(): void
    {
        $this->forum->clock += Task::CLAIM_TTL_S + 1;
        $this->forum->platform()->releaseStaleClaims(Task::CLAIM_TTL_S);
    }

    private function releaseAndDeliver(int $pid, string $verdict): void
    {
        $this->release();
        self::assertSame(Status::PENDING, $this->forum->row($pid)['status'], 'the guard: given back');
        // Another process: its own objects over the same database.
        $mine = $this->forum->plugin;
        $this->forum->plugin = Plugin::build($this->forum->platform(), new Gateway(new ReportTransport()));
        self::assertSame(200, $this->forum->deliver(self::payload($pid, ['kwalifikacja' => $verdict])));
        $this->forum->plugin = $mine;
    }
}
