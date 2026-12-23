<?php

declare(strict_types=1);

namespace Minos\MyBB\Tests\Support;

use Minos\MyBB\Consent;
use Minos\MyBB\Gateway;
use Minos\MyBB\Installer;
use Minos\MyBB\Platform;
use Minos\MyBB\Plugin;
use Minos\MyBB\ReportSender;
use Minos\MyBB\Settings;
use Moderation;

/**
 * A test of the shared rules R1–R7: posts with verdicts, a moderator who decides about them
 * through MyBB's `Moderation` (whose hooks reach the plugin), and the task's runs.
 */
abstract class ReportTestCase extends PluginTestCase
{
    /** The moderator. Test data only. */
    protected const MODERATOR = 9;

    protected const VERSION = '3f0c9a41d2b7e8c5';

    /** The address the forum is installed with. */
    protected const GATEWAY = Settings::DEFAULT_GATEWAY_URL;

    /** @var ReportTransport */
    protected $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        $this->gateway = new ReportTransport();
        $this->forum->plugin($this->gateway);
        $GLOBALS['minos_test']['moderators'] = [self::MODERATOR];
    }

    /**
     * A reply of the author with a verdict applied.
     */
    protected function assessed(string $verdict, string $message = 'Zwykła odpowiedź.', array $payload = []): int
    {
        $this->as(self::UID);
        $pid = $this->heldReply($message);
        self::assertSame(200, $this->forum->deliver(self::payload($pid, $payload + ['kwalifikacja' => $verdict])));
        return $pid;
    }

    /**
     * A thread of the author with a verdict applied.
     *
     * @return array{0:int,1:int} Its tid and its first post.
     */
    protected function assessedThread(string $verdict, string $message = 'Pierwszy post.'): array
    {
        $this->as(self::UID);
        $values = $this->forum->write(true, $message)->return_values;
        self::assertSame(200, $this->forum->deliver(self::payload((int)$values['pid'], ['kwalifikacja' => $verdict])));
        return [(int)$values['tid'], (int)$values['pid']];
    }

    /** A post the gateway blocked and a moderator then approved: one report waits. */
    protected function reported(string $message = 'Zwykła odpowiedź.', array $payload = []): int
    {
        $pid = $this->assessed('zablokowane', $message, $payload + ['kategorie' => ['spam']]);
        $this->moderate()->approve_posts([$pid]);
        return $pid;
    }

    /** MyBB's `Moderation` in the moderator's request. */
    protected function moderate(): Moderation
    {
        $this->as(self::MODERATOR);
        return new Moderation();
    }

    /** Who makes the requests from now on. */
    protected function as(int $uid): void
    {
        $this->forum->mybb->user = ['uid' => $uid, 'username' => 'Konto ' . $uid, 'email' => 'konto' . $uid . '@example.com',
            'postnum' => 3, 'moderateposts' => 0];
    }

    protected function consent(string $value = '1'): void
    {
        $this->forum->set([Settings::REPORT_CONSENT => $value]);
    }

    /**
     * The settings form, saved as MyBB saves it: the plugin's hook, the settings it left in
     * `upsetting`, `rebuild_settings`.
     *
     * @param array<string,string> $values  Settings.
     * @param array<string,string> $secrets Typed secrets.
     * @param array<string,string> $clear   Secrets to clear.
     */
    protected function saveSettings(array $values, array $secrets = [], array $clear = []): void
    {
        $this->forum->mybb->request_method = 'post';
        $this->forum->mybb->input = ['upsetting' => $values, Installer::SECRET_INPUT => $secrets, Installer::SECRET_CLEAR => $clear];
        minos_hook_settings_change();
        $this->forum->set($this->forum->mybb->input['upsetting']);
        $this->forum->mybb->input = [];
        $this->forum->mybb->request_method = 'get';
    }

    /** A run of the plugin's task. */
    protected function runTask(int $now = TIME_NOW): void
    {
        $user = $this->forum->mybb->user;
        $this->forum->mybb->user = [];
        $this->forum->plugin->task->run($now);
        $this->forum->mybb->user = $user;
    }

    /**
     * What another process of the forum has: its own objects over the same database, with the
     * gateway answering it by its own script.
     *
     * @return array{installer:Installer,consent:Consent,sender:ReportSender,gateway:ReportTransport,platform:Platform}
     */
    protected function otherProcess(): array
    {
        $platform = $this->forum->platform();
        $gateway = new ReportTransport();
        $sender = new ReportSender($platform, new Gateway($gateway));
        $consent = new Consent($platform, $sender);
        return ['installer' => new Installer($platform, $consent), 'consent' => $consent, 'sender' => $sender,
            'gateway' => $gateway, 'platform' => $platform];
    }

    /**
     * A whole run of the task in another process: one MyBB had started before the task went off.
     *
     * @return ReportTransport What it sent.
     */
    protected function runInAnotherProcess(int $now): ReportTransport
    {
        $gateway = new ReportTransport();
        $user = $this->forum->mybb->user;
        $this->forum->mybb->user = [];
        Plugin::build($this->forum->platform(), new Gateway($gateway))->task->run($now);
        $this->forum->mybb->user = $user;
        return $gateway;
    }

    /** @return array<int,array<string,mixed>> The reports kept, oldest first. */
    protected function reports(): array
    {
        return array_reverse($this->forum->platform()->recentReports(1000));
    }

    /** @return array<int,array<string,mixed>> What was sent as reports. */
    protected function sentReports(): array
    {
        return array_values($this->gateway->sentTo(Gateway::REPORT_PATH));
    }

    /** @return array<int,array<string,mixed>> What was sent as withdrawals. */
    protected function sentWithdrawals(): array
    {
        return array_values($this->gateway->sentTo(Gateway::WITHDRAWAL_PATH));
    }

    /** @return array<int,array{0:string,1:string}> The scope and the item of each open withdrawal. */
    protected function open(): array
    {
        return array_map(static function (array $row): array {
            return [$row['scope'], $row['item_id']];
        }, $this->forum->platform()->openWithdrawals());
    }

    /** @return array<int,array{0:string,1:string}> The log's events with their codes, oldest first. */
    protected function events(): array
    {
        return array_map(static function (array $entry): array {
            return [$entry['event'], $entry['code']];
        }, $this->logEntries());
    }

    /**
     * A table of the plugin as an earlier version made it: built again without some columns,
     * its rows kept (SQLite drops a column only since 3.35).
     *
     * @param array<int,string> $columns
     */
    protected function dropColumns(string $table, array $columns): void
    {
        $sql = (string)$this->forum->pdo->query("SELECT sql FROM sqlite_master WHERE name='mybb_" . $table . "'")->fetchColumn();
        foreach ($columns as $column) {
            $sql = (string)preg_replace('/,\s*' . $column . ' (?:[^,()]|\([^)]*\))*/', '', $sql, 1, $dropped);
            self::assertSame(1, $dropped, 'the guard: ' . $column);
        }
        $rows = $this->forum->pdo->query('SELECT * FROM mybb_' . $table)->fetchAll(\PDO::FETCH_ASSOC);
        $this->forum->pdo->exec('DROP TABLE mybb_' . $table);
        $this->forum->pdo->exec($sql);
        foreach ($rows as $row) {
            $this->forum->db->insert_query($table, array_diff_key($row, array_flip($columns)));
        }
        self::assertFalse($this->forum->db->field_exists($columns[0], $table));
    }

    /** Everything the plugin's own tables hold, as text. */
    protected function stored(): string
    {
        $all = '';
        foreach (['minos_reports', 'minos_withdrawals', 'minos_relayed', 'minos_log'] as $table) {
            $all .= json_encode($this->forum->pdo->query('SELECT * FROM mybb_' . $table)->fetchAll(\PDO::FETCH_ASSOC),
                JSON_UNESCAPED_UNICODE);
        }
        return $all;
    }

    /** @return array{key_fp:string,gateway:string,at:int} The record of texts under the forum's key and address. */
    protected static function relayedAt(int $at): array
    {
        return ['key_fp' => self::fingerprint(), 'gateway' => self::GATEWAY, 'at' => $at];
    }

    protected static function fingerprint(string $key = Forum::KEY): string
    {
        return hash('sha256', $key);
    }
}
