<?php

declare(strict_types=1);

namespace Minos\MyBB;

/**
 * The part of {@see Platform} that keeps what waits to be told to the gateway: reports of
 * wrong verdicts and withdrawals of the consent (shared rules R1–R7 of client-php's
 * `docs/plugin-behaviour.md`). In a file of its own for its size; nothing but `Platform`
 * uses it, so MyBB's `$db` stays behind that one class.
 *
 * - `minos_reports`: one row per reported decision of a moderator, `queued` → `sending` (the
 *   request is on its way) → `sent` or `refused`, forgotten 30 days after the decision
 *   whatever its state. It holds the assessed text only while it waits and only when the
 *   consent was on at the decision; nothing about the author or the moderator.
 * - `minos_withdrawals`: `queued` until the gateway confirms it, then `done`. A key withdraws
 *   only what it relayed, and only at the gateway that relayed it, so each names its place: the
 *   key — by a SHA-256 fingerprint, never the key — and the address. An address of '' is
 *   whichever is set (a row from before the column).
 * - `minos_relayed`: that a text left the forum for such a place, and when, until a withdrawal
 *   of everything is confirmed there. While it is there, the key must not be replaced.
 *
 * Another request may change every row while this one waits for the gateway, so nothing is
 * written back from a copy: a request takes a row with one conditional `UPDATE` and records its
 * answer with another, on the row as it is then, if it is still there.
 * No PHP 8 syntax.
 */
trait ReportTables
{
    /**
     * Whether the tables exist, with the newest column of the last one: not after the plugin's
     * files were replaced without an activation, which brings every table up to date
     * ({@see Platform::createTables}). Until then the plugin only holds new posts, reads and
     * writes nothing of its own, and the ACP says so.
     */
    public function reportTablesExist(): bool
    {
        return (bool)$this->db->table_exists(self::REPORTS_TABLE)
            && (bool)$this->db->table_exists(self::WITHDRAWALS_TABLE)
            && (bool)$this->db->table_exists(self::RELAYED_TABLE)
            && (bool)$this->db->field_exists('gateway', self::RELAYED_TABLE);
    }

    /**
     * Records what a moderator decided about a post the gateway gave a verdict on: one
     * conditional `UPDATE`, so the same decision seen twice is recorded — and reported — once
     * (shared rule R5).
     *
     * @param int    $pid    The post.
     * @param int    $rev    The revision the verdict is about.
     * @param string $before What the row said when it was read ('' for no decision yet).
     * @param string $label  What the decision means: `bezpieczne` or `zablokowane`.
     * @return bool True for the one caller that changed it.
     */
    public function claimDecision(int $pid, int $rev, string $before, string $label): bool
    {
        if ($before === $label) {
            return false;
        }
        $this->db->update_query(self::PENDING_TABLE, ['decided' => $this->db->escape_string($label)],
            "pid='" . $pid . "' AND rev='" . $rev . "' AND decided='" . $this->db->escape_string($before) . "'");
        return (int)$this->db->affected_rows() === 1;
    }

    /**
     * Queues a report, due now.
     *
     * @param array<string,int|string> $report `pid`, `item_id`, `wersja`, `from_label`,
     *     `from_category`, `to_label`, `profile`, `assessed_text` ('' for none), `text_sha256`.
     * @param int                      $now    Unix seconds.
     */
    public function addReport(array $report, int $now): void
    {
        $this->db->insert_query(self::REPORTS_TABLE, $this->escaped($report + [
            'status' => ReportSender::QUEUED, 'outcome' => '', 'error_code' => '', 'attempts' => 0,
            'created_at' => $now, 'started_at' => 0, 'retry_at' => $now, 'text_out' => 0, 'key_fp' => '', 'text_at' => 0,
            'gateway' => '',
        ]));
    }

    /**
     * One report.
     *
     * @return array<string,mixed>|null
     */
    public function report(int $rid): ?array
    {
        return $this->rows(self::REPORTS_TABLE, "rid='" . $rid . "'", [])[0] ?? null;
    }

    /**
     * The newest reports, for the ACP page.
     *
     * @return array<int,array<string,mixed>> Newest first.
     */
    public function recentReports(int $limit): array
    {
        return $this->rows(self::REPORTS_TABLE, '', ['order_by' => 'rid', 'order_dir' => 'DESC', 'limit' => $limit]);
    }

    /**
     * Reports to send now: due, or left `sending` by a request that died with its process —
     * the same report again (counted twice is the safer error, shared rule R4).
     *
     * @param int $now   Unix seconds.
     * @param int $stale A request that started before this moment is dead.
     * @param int $limit At most this many.
     * @return array<int,array<string,mixed>> Oldest first.
     */
    public function dueReports(int $now, int $stale, int $limit): array
    {
        return $this->rows(self::REPORTS_TABLE, self::reportIsDue($now, $stale),
            ['order_by' => 'rid', 'order_dir' => 'ASC', 'limit' => $limit]);
    }

    /**
     * Marks a report as on its way, and whether it holds a text — before the consent is read,
     * so that a withdrawal asked for from here on waits for this request (shared rule R6).
     *
     * @return bool True for the one caller that took it.
     */
    public function claimReport(int $rid, int $now, int $stale): bool
    {
        $this->db->write_query('UPDATE ' . $this->prefix . self::REPORTS_TABLE . " SET status='" . ReportSender::SENDING
            . "', started_at='" . $now . "', attempts=attempts+1, text_out=CASE WHEN assessed_text<>'' THEN 1 ELSE 0 END"
            . " WHERE rid='" . $rid . "' AND (" . self::reportIsDue($now, $stale) . ')');
        return (int)$this->db->affected_rows() === 1;
    }

    /**
     * Changes a report while the request that started at a moment still holds it.
     *
     * @param array<string,int|string> $fields Columns to set.
     */
    public function updateReport(int $rid, int $started, array $fields): void
    {
        $this->db->update_query(self::REPORTS_TABLE, $this->escaped($fields), "rid='" . $rid . "' AND status='"
            . ReportSender::SENDING . "' AND started_at='" . $started . "'");
    }

    /**
     * Whether a report that holds a text may still be on its way to the gateway.
     *
     * @param int $stale A request that started before this moment is dead.
     */
    public function textInFlight(int $stale): bool
    {
        return $this->countRows(self::REPORTS_TABLE,
            "status='" . ReportSender::SENDING . "' AND text_out='1' AND started_at>='" . $stale . "'") > 0;
    }

    /**
     * Deletes the text every waiting report holds; the reports stay, with labels only.
     */
    public function dropReportTexts(): void
    {
        $this->db->update_query(self::REPORTS_TABLE, ['assessed_text' => ''], "assessed_text<>''");
    }

    /**
     * How many reports wait to be sent.
     */
    public function waitingReports(): int
    {
        return $this->countRows(self::REPORTS_TABLE,
            "status IN ('" . ReportSender::QUEUED . "','" . ReportSender::SENDING . "')");
    }

    /**
     * Forgets reports queued, and withdrawals confirmed, before a moment (shared rule A8).
     */
    public function pruneReports(int $before): void
    {
        $this->db->delete_query(self::REPORTS_TABLE, "created_at<'" . $before . "'");
        $this->db->delete_query(self::WITHDRAWALS_TABLE,
            "status='" . ReportSender::DONE . "' AND handled_at<'" . $before . "'");
    }

    /**
     * Queues a withdrawal, due now, then deletes the texts it covers from the waiting
     * reports (shared rule R6). It takes the place of an open one for the same thing — one
     * of everything, of every open one of its key and address — which is deleted only once this
     * one is stored.
     *
     * @param string $scope {@see ReportSender::ALL} or {@see ReportSender::ONE}.
     * @param string $item  The item id the report used, for `ONE`.
     * @param string $key   The fingerprint of the key the texts went under.
     * @param string $gateway The address they went to.
     * @param int    $now   Unix seconds.
     */
    public function withdraw(string $scope, string $item, string $key, string $gateway, int $now): void
    {
        $this->queueWithdrawal($scope, $item, $key, $gateway, $now);
        if ($scope === ReportSender::ONE) {
            $this->db->update_query(self::REPORTS_TABLE, ['assessed_text' => ''],
                "assessed_text<>'' AND item_id='" . $this->db->escape_string($item) . "'");
        } else {
            $this->dropReportTexts();
        }
    }

    /**
     * {@see withdraw} without deleting a waiting text: for a key that another one replaced while
     * the consent stands. What waits goes under the new key.
     */
    public function queueWithdrawal(string $scope, string $item, string $key, string $gateway, int $now): void
    {
        $one = $scope === ReportSender::ONE;
        $same = "status='" . ReportSender::QUEUED . "' AND " . $this->at($key, [$gateway])
            . ($one ? " AND scope='" . ReportSender::ONE . "' AND item_id='" . $this->db->escape_string($item) . "'" : '');
        $before = $this->rows(self::WITHDRAWALS_TABLE, $same, ['order_by' => 'wid', 'order_dir' => 'ASC']);
        // The gateway's last answer to this key, when it first said it does not know it, and
        // since when another key is in its place.
        $known = null;
        foreach ($before as $row) {
            $known = $row['scope'] === $scope ? $row : $known;
        }
        $this->db->insert_query(self::WITHDRAWALS_TABLE, $this->escaped([
            'scope' => $scope, 'item_id' => $one ? $item : '', 'key_fp' => $key, 'status' => ReportSender::QUEUED,
            'error_code' => (string)($known['error_code'] ?? ''), 'http_status' => (int)($known['http_status'] ?? 0),
            'refused_at' => (int)($known['refused_at'] ?? 0),
            'waits_since' => max(array_merge([0], array_map('intval', array_column($before, 'waits_since')))), 'attempts' => 0, 'created_at' => $now, 'retry_at' => $now,
            'handled_at' => 0, 'gateway' => $gateway,
        ]));
        if ($before !== []) {
            $this->db->delete_query(self::WITHDRAWALS_TABLE,
                "wid IN ('" . implode("','", array_map('intval', array_column($before, 'wid'))) . "')");
        }
    }

    /**
     * Every withdrawal the gateway has not confirmed, oldest first.
     *
     * @return array<int,array<string,mixed>>
     */
    public function openWithdrawals(): array
    {
        return $this->rows(self::WITHDRAWALS_TABLE, "status='" . ReportSender::QUEUED . "'",
            ['order_by' => 'wid', 'order_dir' => 'ASC']);
    }

    /**
     * Takes an open withdrawal for one request, and puts its next one off, so that two runs do
     * not both send it and one that dies is followed by another.
     *
     * @param int  $now  Unix seconds.
     * @param int  $next When it is due again if this request's answer is never recorded.
     * @param bool $any  Also one that is not due yet.
     * @return bool True for the one caller that took it; false too when it is not open any more.
     */
    public function claimWithdrawal(int $wid, int $now, int $next, bool $any): bool
    {
        $this->db->write_query('UPDATE ' . $this->prefix . self::WITHDRAWALS_TABLE . " SET attempts=attempts+1, retry_at='"
            . $next . "' WHERE wid='" . $wid . "' AND status='" . ReportSender::QUEUED . "'"
            . ($any ? '' : " AND retry_at<='" . $now . "'"));
        return (int)$this->db->affected_rows() === 1;
    }

    /**
     * Records the answer on a withdrawal that is still open. One asked for again while its
     * request was on its way has another row: the answer says nothing about that one.
     *
     * @param array<string,int|string> $fields Columns to set.
     */
    public function updateWithdrawal(int $wid, array $fields): void
    {
        $this->db->update_query(self::WITHDRAWALS_TABLE, $this->escaped($fields),
            "wid='" . $wid . "' AND status='" . ReportSender::QUEUED . "'");
    }

    /**
     * Forgets a withdrawal no key can ever send ({@see ReportSender::isHopeless}), or one that
     * covers nothing ({@see ReportSender::dropVoidWithdrawals}).
     */
    public function dropWithdrawal(int $wid): void
    {
        $this->db->delete_query(self::WITHDRAWALS_TABLE, "wid='" . $wid . "'");
    }

    /**
     * Asks again for what was withdrawn — and confirmed — since a report with a text it covers
     * left: the text may have arrived after it (shared rule R6).
     *
     * @param string $item  The report's item id.
     * @param string $key   The fingerprint of the key it went under.
     * @param string $gateway The address it went to.
     * @param int    $since When the report's request started.
     * @param int    $now   Unix seconds.
     */
    public function reopenWithdrawnSince(string $item, string $key, string $gateway, int $since, int $now): void
    {
        $done = $this->rows(self::WITHDRAWALS_TABLE, "status='" . ReportSender::DONE . "' AND "
            . $this->at($key, [$gateway, '']) . " AND handled_at>='" . $since . "' AND (scope='" . ReportSender::ALL
            . "' OR item_id='" . $this->db->escape_string($item) . "')", []);
        foreach (array_unique(array_column($done, 'scope')) as $scope) {
            $this->withdraw((string)$scope, $item, $key, $gateway, $now);
        }
    }

    /**
     * Records that a report's text leaves the forum under a key for an address, before it does.
     *
     * @param int $rid The report.
     * @param int $at  When its request started.
     */
    public function markRelayed(string $key, string $gateway, int $rid, int $at): void
    {
        $this->db->insert_query(self::RELAYED_TABLE, $this->escaped(['key_fp' => $key, 'rid' => $rid, 'relayed_at' => $at,
            'gateway' => $gateway]));
    }

    /**
     * The newest record of {@see markRelayed}: a higher one later means that a text left since.
     */
    public function lastRelayed(): int
    {
        return (int)$this->db->fetch_field($this->db->simple_select(self::RELAYED_TABLE, 'MAX(kid) AS kid'), 'kid');
    }

    /**
     * Takes {@see markRelayed} back: the gateway's answer says that this request's text did not
     * reach the review. What an earlier request left there stays recorded.
     */
    public function unmarkRelayed(int $rid, int $at): void
    {
        $this->db->delete_query(self::RELAYED_TABLE, "rid='" . $rid . "' AND relayed_at='" . $at . "'");
    }

    /**
     * Keeps one record of a key's texts at an address: the older ones say nothing the newest
     * does not. Called once that one's text may be at the review.
     */
    public function mergeRelayed(string $key, string $gateway, int $rid, int $at): void
    {
        $this->db->delete_query(self::RELAYED_TABLE, $this->at($key, [$gateway]) . " AND relayed_at<='"
            . $at . "' AND NOT (rid='" . $rid . "' AND relayed_at='" . $at . "')");
    }

    /**
     * Every place a text left for, with no withdrawal of everything confirmed there since.
     *
     * @return array<string,array{key_fp:string,gateway:string,at:int}> By {@see ReportSender::place};
     *     `at`: when a text last left for it.
     */
    public function relayed(): array
    {
        $relayed = [];
        foreach ($this->rows(self::RELAYED_TABLE, '', ['order_by' => 'kid', 'order_dir' => 'ASC']) as $row) {
            $place = ReportSender::place($row);
            $relayed[$place] = ['key_fp' => (string)$row['key_fp'], 'gateway' => (string)$row['gateway'],
                'at' => max($relayed[$place]['at'] ?? 0, (int)$row['relayed_at'])];
        }
        return $relayed;
    }

    /**
     * Every place one post's text may have left for: where its reports say it last did, and where
     * any text did since the first of them was made. A report that got no answer is sent again to
     * the address set by then, and names only the last one.
     *
     * @param string $item The reports' item id.
     * @return array<string,array{key_fp:string,gateway:string}> By {@see ReportSender::place}.
     */
    public function placesOfText(string $item): array
    {
        $places = [];
        $first = null;
        foreach ($this->rows(self::REPORTS_TABLE, "text_at>'0' AND item_id='" . $this->db->escape_string($item) . "'", []) as $row) {
            $places[ReportSender::place($row)] = ['key_fp' => (string)$row['key_fp'], 'gateway' => (string)$row['gateway']];
            $first = min($first ?? PHP_INT_MAX, (int)$row['created_at']);
        }
        foreach ($first === null ? [] : $this->relayed() as $place => $row) {
            if ($row['at'] >= $first) {
                $places[$place] = ['key_fp' => $row['key_fp'], 'gateway' => $row['gateway']];
            }
        }
        return $places;
    }

    /**
     * Forgets that texts left under a key for some addresses up to a moment: they were withdrawn,
     * or can never be.
     *
     * @param array<int,string> $gateways The addresses.
     */
    public function forgetRelayed(string $key, array $gateways, int $upTo): void
    {
        $at = $this->at($key, $gateways);
        $this->db->delete_query(self::RELAYED_TABLE, $at . " AND relayed_at<='" . $upTo . "'");
        $this->db->update_query(self::REPORTS_TABLE, ['text_at' => 0], $at . " AND text_at<='" . $upTo . "'");
    }

    /**
     * Forgets that one post's text is at the review: its withdrawal is queued for every place it
     * may be at ({@see placesOfText}).
     */
    public function forgetRelayedItem(string $item): void
    {
        $this->db->update_query(self::REPORTS_TABLE, ['text_at' => 0], "item_id='" . $this->db->escape_string($item) . "'");
    }

    /**
     * A setting as the database holds it now, whatever this request loaded when it began: a
     * text must not leave on a consent another request has withdrawn since (shared rule R3).
     *
     * @param string $name The setting.
     * @return string The value; '' when there is none.
     */
    public function storedSetting(string $name): string
    {
        return (string)$this->db->fetch_field($this->db->simple_select('settings', 'value',
            "name='" . $this->db->escape_string($name) . "'"), 'value');
    }

    /**
     * A thread as a decision about it reads: its first post, its visibility, and whether other
     * posts in it are visible.
     *
     * @return array{pid:int,visible:int,others:bool}|null Null without the thread or its first
     *     post (a redirect, a thread whose posts were merged away).
     */
    public function threadForDecision(int $tid): ?array
    {
        $thread = $this->db->fetch_array($this->db->simple_select('threads', 'firstpost, visible', "tid='" . $tid . "'"));
        $pid = is_array($thread) ? (int)$thread['firstpost'] : 0;
        if ($pid === 0 || $this->countRows('posts', "pid='" . $pid . "' AND tid='" . $tid . "'") === 0) {
            return null;
        }
        return ['pid' => $pid, 'visible' => (int)$thread['visible'],
            'others' => $this->countRows('posts', "tid='" . $tid . "' AND pid<>'" . $pid . "' AND visible='1'") > 0];
    }

    /**
     * Whether this request is one in which a person decides about posts, and not the plugin's
     * own step: a signed-in user, no scheduled task, and in the ACP only its moderation queue
     * — its other pages delete posts with a user, a forum or a ban, or run a task.
     */
    public function personDecides(): bool
    {
        $page = $this->acpLocation();
        return $this->acting === 0 && $this->currentUserId() > 0 && !defined('IN_TASK')
            && ($page['module'] === '' || ($page['module'] === 'forum' && $page['action'] === 'moderation_queue'));
    }

    /**
     * Adds a sentence to what MyBB's plugin list says once the plugin is uninstalled
     * (`plugins.php` reads `$lang->success_plugin_uninstalled` after `minos_uninstall()`): no
     * page of the plugin is left to say it.
     *
     * @param string $html The sentence (already escaped).
     */
    public function addToUninstalledMessage(string $html): void
    {
        $this->lang->success_plugin_uninstalled = trim((string)($this->lang->success_plugin_uninstalled ?? '')
            . ' ' . $html);
    }

    /**
     * The same for a deactivation: `plugins.php` puts its message into the page's global
     * `$message` before it calls `minos_deactivate()`, and shows it after.
     *
     * @param string $html The sentence (already escaped).
     */
    public function addToDeactivatedMessage(string $html): void
    {
        $message = $GLOBALS['message'] ?? '';
        $GLOBALS['message'] = trim((is_string($message) ? $message : '') . ' ' . $html);
    }

    /**
     * MyBB's token for the ACP's POST forms (`my_post_key`): `admin/index.php` turns a POST
     * without it into a GET before the `admin_load` hook runs.
     */
    public function postCode(): string
    {
        return (string)($this->mybb->post_code ?? '');
    }

    /**
     * The condition of a row about one key at some addresses.
     *
     * @param array<int,string> $gateways The addresses.
     */
    private function at(string $key, array $gateways): string
    {
        return "key_fp='" . $this->db->escape_string($key) . "' AND gateway IN ('"
            . implode("','", array_map([$this->db, 'escape_string'], $gateways)) . "')";
    }

    /**
     * The condition of a report to send now.
     */
    private static function reportIsDue(int $now, int $stale): string
    {
        return "(status='" . ReportSender::QUEUED . "' AND retry_at<='" . $now . "') OR (status='"
            . ReportSender::SENDING . "' AND started_at<'" . $stale . "')";
    }

    private function countRows(string $table, string $where): int
    {
        return (int)$this->db->fetch_field($this->db->simple_select($table, 'COUNT(*) AS n', $where), 'n');
    }
}
