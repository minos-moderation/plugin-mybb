<?php

declare(strict_types=1);

namespace Minos\MyBB;

/**
 * The plugin in MyBB's admin control panel.
 *
 * - The key and the webhook secret: the settings page shows an empty password field and,
 *   beside it, only the stored value's prefix ({@see Settings::prefixOf}); a typed value
 *   replaces the stored one, an empty field keeps it, a checkbox clears it.
 * - A notice on every ACP page (the log page too) while the plugin is switched on but
 *   cannot work (what is missing), while the gateway's last answer to a submission was a
 *   configuration error (its code — never content), while the last answer at the
 *   gateway's address was a `2xx` other than `202` (something else answers there: the
 *   posts are retried, the address should be checked), and while the gateway refuses posts
 *   until a known moment — the key's daily limit, or an overload — with that moment: new
 *   posts get the failure mode until then. The first accepted submission clears it. And
 *   while the webhook refuses deliveries for their signature ({@see Receiver::rejections}):
 *   how many since the last one that passed, when, and what the reason points at — the
 *   secret, the server's clock, or a header that is not the gateway's — so a wrong secret
 *   shows without reading any server log. A verified delivery or a newly saved secret
 *   clears it. Whatever the switch, a deactivation that did not finish ({@see leavingNotices}).
 * - A page under Tools & Maintenance → Logs → "Minos — dziennik": the configuration's
 *   state, the verdicts of the last 7 days ({@see verdictFigures}: the median and the 95th
 *   percentile of the time from the gateway's `202` to the verdict, and how many of each
 *   verdict), the posts that need a look (held, waiting, published unassessed, decided by a
 *   human) with the gateway's masked text of a censored post the plugin kept in the queue,
 *   the posts the gateway flagged with `wsparcie` (the author may need support) on their
 *   own list, and the log of codes. Each list shows its 50 newest rows.
 *
 * And what the shared rules R1–R7 ask an administrator to know: beside the consent setting,
 * what waits to be sent and a text the review did not take; on every ACP page — also while the
 * plugin is switched off — a report the gateway refused, a withdrawal it did not confirm, and
 * a key that was not replaced because texts that left under it are not withdrawn; on the
 * plugin's page, the reports, each with a button that withdraws its text from the review.
 *
 * Everything shown is escaped here; the texts are the Polish language file's.
 * No PHP 8 syntax.
 */
final class Admin
{
    /** The page's action under the `tools` module. */
    public const ACTION = 'minos';

    /** Rows per table on the page. */
    private const ROWS = 50;

    /** The window of the verdict figures, in seconds. */
    public const FIGURES_WINDOW_S = 7 * 86400;

    /** The gateway's verdicts, in the order the page counts them (wire values). */
    public const VERDICTS = ['bezpieczne', 'ocenzurowane', 'zablokowane', 'nieocenione'];

    /** The input of the page's button that withdraws one report's text: the report's id. */
    public const WITHDRAW = 'minos_withdraw';

    /** @var Platform */
    private $platform;

    /** @var Consent */
    private $consent;

    public function __construct(Platform $platform, Consent $consent)
    {
        $this->platform = $platform;
        $this->consent = $consent;
    }

    /**
     * `admin_config_settings_change`: before MyBB saves the settings, a typed key or secret
     * is moved into `upsetting`; an empty field keeps the stored value. The withdrawal of a
     * consent switched off is stored first ({@see Consent::beforeSettingsSaved}), and a key
     * under which texts left is kept until they are withdrawn: no other key can do it (shared
     * rule R7).
     *
     * @param int|null $now Unix seconds (now by default).
     */
    public function onSettingsChange(?int $now = null): void
    {
        if ($this->platform->requestMethod() !== 'post') {
            return;
        }
        if ($this->platform->state(Consent::NOT_SAVED) !== null) {
            $this->platform->setState(Consent::NOT_SAVED, null);
        }
        $this->consent->beforeSettingsSaved($now ?? time());
        $stored = new Settings($this->platform->settings());
        $typed = $this->platform->input(Installer::SECRET_INPUT);
        $clear = $this->platform->input(Installer::SECRET_CLEAR);
        foreach (Settings::SECRET_NAMES as $name) {
            $value = is_array($typed) && is_string($typed[$name] ?? null) ? trim($typed[$name]) : '';
            if ($value === '' && (!is_array($clear) || empty($clear[$name]))) {
                continue;
            }
            if ($name === Settings::API_KEY && $value !== $stored->apiKey()
                && ReportSender::keyIsLocked($this->platform, $stored->keyFingerprint())) {
                $this->platform->setState(Consent::NOT_SAVED, Consent::KEY_KEPT);
                continue;
            }
            $this->platform->submitSetting($name, $value);
            if ($name === Settings::WEBHOOK_SECRET) {
                // The refusals counted so far were checked against the old secret.
                $this->platform->setState(Receiver::REJECTED, null);
            }
        }
    }

    /**
     * `admin_formcontainer_output_row`: beside a secret setting, its prefix and a "clear"
     * box; beside the secret, the webhook address to register with the key; beside the consent
     * to human review, what waits to be sent.
     *
     * @param array<string,mixed> $args MyBB's hook arguments (references).
     */
    public function onFormRow(array &$args): void
    {
        $id = is_array($args['row_options'] ?? null) ? (string)($args['row_options']['id'] ?? '') : '';
        if ($id === 'row_setting_' . Settings::REPORT_CONSENT) {
            foreach ($this->reportStatus(time()) as $line) {
                $args['description'] = (string)($args['description'] ?? '') . '<br /><strong>' . self::e($line) . '</strong>';
            }
            return;
        }
        $name = substr($id, strlen('row_setting_'));
        if (strncmp($id, 'row_setting_', 12) !== 0 || !in_array($name, Settings::SECRET_NAMES, true)) {
            return;
        }
        $prefix = Settings::prefixOf((string)($this->platform->settings()[$name] ?? ''));
        $note = $prefix === ''
            ? $this->platform->lang('minos_secret_missing')
            : $this->platform->lang('minos_secret_saved', self::e($prefix));
        if ($name === Settings::WEBHOOK_SECRET) {
            $note .= '<br />' . $this->platform->lang('minos_webhook_url_hint',
                self::e(Settings::webhookUrl($this->platform->boardUrl())));
        }
        $args['description'] = (string)($args['description'] ?? '') . '<br />' . $note;
        if ($prefix !== '') {
            $args['content'] = (string)($args['content'] ?? '')
                . ' <label><input type="checkbox" name="' . Installer::SECRET_CLEAR . '[' . self::e($name) . ']" value="1" /> '
                . self::e($this->platform->lang('minos_secret_clear')) . '</label>';
        }
    }

    /**
     * `admin_tools_action_handler`: registers the page.
     *
     * @param array<string,array<string,string>> $actions MyBB's action list.
     */
    public function onToolsActions(array &$actions): void
    {
        $actions[self::ACTION] = ['active' => self::ACTION, 'file' => self::ACTION];
    }

    /**
     * `admin_tools_menu_logs`: the page's link in the Logs sidebar.
     *
     * @param array<int|string,array<string,string>> $menu MyBB's menu.
     */
    public function onToolsMenuLogs(array &$menu): void
    {
        $menu[] = [
            'id'    => self::ACTION,
            'title' => $this->platform->lang('minos_acp_menu'),
            'link'  => 'index.php?module=tools-' . self::ACTION,
        ];
    }

    /**
     * `admin_tools_permissions`: the page's permission for non-super administrators.
     *
     * @param array<string,string> $permissions MyBB's permission list.
     */
    public function onToolsPermissions(array &$permissions): void
    {
        $permissions[self::ACTION] = $this->platform->lang('minos_acp_permission');
    }

    /**
     * `admin_load`: the notice, and the page itself when it is the one being loaded
     * (MyBB would otherwise require a module file the plugin does not ship).
     */
    public function onLoad(): void
    {
        $location = $this->platform->acpLocation();
        $ours = $location['module'] === 'tools' && $location['action'] === self::ACTION;
        if ($ours && $this->platform->requestMethod() === 'post' && $this->platform->input(self::WITHDRAW) !== null) {
            $this->withdrawOne((int)$this->platform->input(self::WITHDRAW), time());
        }
        $notice = $this->notice();
        if ($notice !== null) {
            $this->platform->acpMessage($notice);
        }
        if ($ours) {
            $this->platform->acpOutput($this->platform->lang('minos_acp_title'), $this->page());
        }
    }

    /**
     * The notice, if one is due.
     *
     * @param int|null $now Unix seconds (now by default).
     * @return string|null Escaped HTML, or null.
     */
    public function notice(?int $now = null): ?string
    {
        $now = $now ?? time();
        $settings = new Settings($this->platform->settings());
        $notices = array_merge(array_map([self::class, 'e'], $this->leavingNotices()),
            $settings->enabled() ? $this->moderationNotices($settings, $now) : [],
            array_map([self::class, 'e'], $this->reportNotices($settings, $now)));
        return $notices === [] ? null : implode('<br />', $notices);
    }

    /**
     * The notice about a deactivation, or an uninstall, that did not finish: its request died
     * between the first step of {@see Installer::deactivate} and MyBB's own record of it, so MyBB
     * goes on calling the plugin while its task is off and {@see Installer::LEAVING} holds back
     * every run. Nothing but a person ends that. Another administrator's page may show it for the
     * seconds a deactivation takes.
     *
     * @return array<int,string> Texts, not escaped.
     */
    private function leavingNotices(): array
    {
        $since = $this->platform->state(Installer::LEAVING);
        return $since === null || !$this->platform->isPluginActive() ? []
            : [$this->platform->lang('minos_notice_leaving', date('Y-m-d H:i', (int)$since))];
    }

    /**
     * The notices about assessing posts, while the plugin is switched on.
     *
     * @return array<int,string> Escaped HTML.
     */
    private function moderationNotices(Settings $settings, int $now): array
    {
        $problems = $settings->problems();
        if ($problems !== []) {
            return [self::e($this->platform->lang('minos_notice_problems', $this->problemList($problems)))];
        }
        $notices = [];
        // Every ACP page asks; a missing table must not turn that into a database error.
        $last = $this->platform->tablesExist() ? $this->platform->lastLog(['config_error', 'recovered']) : null;
        if ($last !== null && $last['event'] === 'config_error') {
            $notices[] = self::e($this->platform->lang('minos_notice_config_error', (string)$last['code'],
                date('Y-m-d H:i', (int)$last['dateline'])));
        }
        // The gateway's own code (checked against `[a-z0-9_]` by Gateway::classify) and a
        // time: never the key, never the answer's body.
        $refusal = $this->platform->state(Submitter::REFUSAL);
        if (is_array($refusal) && (int)($refusal['until'] ?? 0) > $now) {
            $key = (string)($refusal['kod'] ?? '') === Submitter::DAILY_LIMIT ? 'minos_notice_daily_limit' : 'minos_notice_overloaded';
            $notices[] = self::e($this->platform->lang($key, date('Y-m-d H:i', (int)$refusal['until']), (string)$refusal['kod']));
        }
        // The last answer at the gateway's address was a 2xx but 202: not the gateway's.
        $foreign = $this->platform->state(Submitter::FOREIGN);
        if (is_array($foreign) && preg_match('/^http_2[0-9]{2}\z/', (string)($foreign['kod'] ?? ''))) {
            $notices[] = self::e($this->platform->lang('minos_notice_foreign', (string)$foreign['kod'],
                date('Y-m-d H:i', (int)($foreign['at'] ?? 0))));
        }
        $rejections = Receiver::rejections($this->platform);
        if ($rejections !== null) {
            $notices[] = self::e($this->platform->lang('minos_notice_signature', (string)$rejections['count'],
                date('Y-m-d H:i', $rejections['at']), $this->platform->lang('minos_signature_' . $rejections['reason'])));
        }
        return $notices;
    }

    /**
     * The notices about reports of wrong verdicts and the consent (shared rules R4, R6, R7),
     * whatever the switch.
     *
     * @return array<int,string> Texts, not escaped.
     */
    private function reportNotices(Settings $settings, int $now): array
    {
        if (!$this->platform->reportTablesExist()) {
            return [$this->platform->lang('minos_notice_not_activated')];
        }
        $notices = [];
        $current = $settings->keyFingerprint();
        $kept = $this->platform->state(Consent::NOT_SAVED);
        if ($kept === Consent::CONSENT_KEPT) {
            $notices[] = $this->platform->lang('minos_notice_consent_kept');
        } elseif ($kept === Consent::KEY_KEPT && ReportSender::keyIsLocked($this->platform, $current)) {
            $notices[] = $this->platform->lang('minos_notice_key_kept');
        }
        $refused = $this->platform->state(ReportSender::REPORT_REFUSED);
        if (is_array($refused) && (int)($refused['at'] ?? 0) > $now - Task::LOG_RETENTION_S) {
            $notices[] = $this->platform->lang('minos_notice_report_refused', (string)($refused['kod'] ?? ''),
                date('Y-m-d H:i', (int)$refused['at']));
        }
        foreach ($this->platform->openWithdrawals() as $row) {
            $status = (int)$row['http_status'];
            if (ReportSender::isHopeless($row)) {
                $notices['hopeless'] = $this->platform->lang('minos_notice_withdraw_unknown_key');
            } elseif ($row['key_fp'] !== $current) {
                $notices['key'] = $this->platform->lang('minos_notice_withdraw_other_key');
            } elseif ((string)$row['error_code'] !== '' && !in_array($row['gateway'], ['', (string)$settings->gatewayUrl()], true)) {
                $notices['gateway ' . $row['gateway']] = $this->platform->lang('minos_notice_withdraw_other_gateway',
                    (string)$row['gateway'], (string)$row['error_code']);
            } elseif ($status >= 300 && $status < 500 && $status !== 408 && $status !== 429) {
                $notices['refused'] = $this->platform->lang('minos_notice_withdraw_refused', (string)$row['error_code']);
            } elseif ((string)$row['error_code'] !== '' || ((int)$row['attempts'] > 0 && $status !== 200)) {
                // Sent again by itself, but a text may still be at the review (shared rule R6).
                $notices['waiting'] = $this->platform->lang('minos_notice_withdraw_waiting',
                    (string)$row['error_code'] !== '' ? (string)$row['error_code'] : 'error');
            }
        }
        $ended = $this->platform->state(ReportSender::WITHDRAW_ENDED);
        if (is_array($ended) && (int)($ended['at'] ?? 0) > $now - Task::LOG_RETENTION_S) {
            $reason = in_array($ended['kod'] ?? null, ReportSender::ENDS, true) ? (string)$ended['kod'] : ReportSender::UNKNOWN_KEY;
            $notices['ended'] = $this->platform->lang('minos_notice_withdraw_ended', date('Y-m-d H:i', (int)$ended['at']),
                $reason, $this->platform->lang('minos_withdraw_ended_' . $reason));
        }
        return array_values($notices);
    }

    /**
     * What waits to be told to the gateway, and a consented text the review did not take.
     *
     * @return array<int,string> Texts, not escaped.
     */
    private function reportStatus(int $now): array
    {
        if (!$this->platform->reportTablesExist()) {
            return [];
        }
        $lines = [];
        $reports = $this->platform->waitingReports();
        if ($reports > 0) {
            $lines[] = $this->platform->lang('minos_reports_waiting', (string)$reports);
        }
        $withdrawals = count($this->platform->openWithdrawals());
        if ($withdrawals > 0) {
            $lines[] = $this->platform->lang('minos_withdrawals_waiting', (string)$withdrawals);
        }
        $lost = (int)$this->platform->state(ReportSender::TEXT_LOST);
        if ($lost > $now - Task::LOG_RETENTION_S) {
            $lines[] = $this->platform->lang('minos_text_lost', date('Y-m-d H:i', $lost));
        }
        return $lines;
    }

    /**
     * The page's button: one report's text is withdrawn from the review (shared rule R6).
     * MyBB has checked the form's token: `admin/index.php` makes a POST without it a GET.
     */
    private function withdrawOne(int $rid, int $now): void
    {
        try {
            $queued = $this->platform->reportTablesExist() && $this->consent->withdrawOne($rid, $now);
        } catch (\Throwable $e) {
            $this->platform->log('error', 'withdraw', 0, $now);
            $this->platform->acpMessage(self::e($this->platform->lang('minos_withdraw_failed')));
            return;
        }
        if ($queued) {
            $this->platform->acpMessage(self::e($this->platform->lang('minos_withdraw_queued')), 'success');
        }
    }

    /**
     * The verdicts the gateway delivered in the last {@see FIGURES_WINDOW_S}: the time from
     * its `202` to the verdict — the median (P50) and the 95th percentile (P95), nearest
     * rank, over the verdicts whose `202` the plugin recorded (a verdict can overtake its
     * `202`, or come for a post whose request timed out on the forum's side) — and how many
     * of each verdict. Read from the plugin's own table: no request to the gateway, no text.
     *
     * @param int $now Unix seconds.
     * @return array{p50:int|null,p95:int|null,timed:int,counts:array<string,int>} Seconds;
     *     null without a timed verdict.
     */
    public function verdictFigures(int $now): array
    {
        $counts = array_fill_keys(self::VERDICTS, 0);
        $seconds = [];
        foreach ($this->platform->answersSince($now - self::FIGURES_WINDOW_S) as $answer) {
            if (isset($counts[$answer['answer']])) {
                $counts[$answer['answer']]++;
            }
            if ($answer['seconds'] !== null) {
                $seconds[] = $answer['seconds'];
            }
        }
        sort($seconds);
        return [
            'p50'    => self::percentile($seconds, 50),
            'p95'    => self::percentile($seconds, 95),
            'timed'  => count($seconds),
            'counts' => $counts,
        ];
    }

    /**
     * The page's body.
     *
     * @param int|null $now Unix seconds (now by default).
     * @return string Escaped HTML.
     */
    public function page(?int $now = null): string
    {
        $now = $now ?? time();
        $settings = new Settings($this->platform->settings());
        if (!$settings->enabled()) {
            $state = $this->platform->lang('minos_acp_state_disabled');
        } elseif ($settings->problems() !== []) {
            $state = $this->platform->lang('minos_acp_state_problems', $this->problemList($settings->problems()));
        } else {
            $state = $this->platform->lang('minos_acp_state_active');
        }
        $html = self::table($this->platform->lang('minos_acp_config'), [], [
            [$this->platform->lang('minos_acp_state'), $state],
            [$this->platform->lang('minos_acp_webhook'), Settings::webhookUrl($this->platform->boardUrl())],
            [$this->platform->lang('minos_acp_mode'), $settings->failOpen() ? Settings::FAIL_OPEN : Settings::FAIL_CLOSED],
        ], '');

        $figures = $this->verdictFigures($now);
        $rows = [
            [$this->platform->lang('minos_acp_figures_p50'), $this->duration($figures['p50'])],
            [$this->platform->lang('minos_acp_figures_p95'), $this->duration($figures['p95'])],
            [$this->platform->lang('minos_acp_figures_timed'), (string)$figures['timed']],
        ];
        foreach ($figures['counts'] as $verdict => $count) {
            $rows[] = [$verdict, (string)$count];
        }
        $html .= self::table($this->platform->lang('minos_acp_figures'), [], $rows,
            $this->platform->lang('minos_acp_figures_desc'));

        $rows = [];
        foreach ($this->platform->attentionRows(self::ROWS) as $row) {
            $rows[] = [
                ['url' => $this->platform->postUrl((int)$row['pid'], (int)$row['tid']), 'text' => '#' . (int)$row['pid']],
                $this->platform->lang((int)$row['auto_published'] === 1 && $row['status'] === Status::PUBLISHED
                    ? 'minos_status_auto_published' : 'minos_status_' . $row['status']),
                $this->verdictLabel((string)$row['verdict']),
                (string)$row['categories'],
                (string)($row['masked_text'] ?? ''),
                (int)$row['support'] === 1 ? $this->platform->lang('minos_acp_support_yes') : '',
                date('Y-m-d H:i', (int)$row['submitted_at']),
            ];
        }
        $html .= self::table($this->platform->lang('minos_acp_attention'), [
            'minos_acp_col_post', 'minos_acp_col_status', 'minos_acp_col_verdict',
            'minos_acp_col_categories', 'minos_acp_col_masked', 'minos_acp_col_support', 'minos_acp_col_time',
        ], $rows, $this->platform->lang('minos_acp_attention_desc'), $this->platform);

        // `wsparcie` on its own list, which the rows above never push out (A7).
        $rows = [];
        foreach ($this->platform->supportRows(self::ROWS) as $row) {
            $rows[] = [
                ['url' => $this->platform->postUrl((int)$row['pid'], (int)$row['tid']), 'text' => '#' . (int)$row['pid']],
                $this->platform->lang((int)$row['auto_published'] === 1 && $row['status'] === Status::PUBLISHED
                    ? 'minos_status_auto_published' : 'minos_status_' . $row['status']),
                $this->verdictLabel((string)$row['verdict']),
                (string)$row['categories'],
                date('Y-m-d H:i', (int)$row['submitted_at']),
            ];
        }
        $html .= self::table($this->platform->lang('minos_acp_support'), [
            'minos_acp_col_post', 'minos_acp_col_status', 'minos_acp_col_verdict', 'minos_acp_col_categories',
            'minos_acp_col_time',
        ], $rows, $this->platform->lang('minos_acp_support_desc'), $this->platform);

        $html .= $this->reportsTable($settings, $now);

        $rows = [];
        foreach ($this->platform->recentLog(self::ROWS) as $entry) {
            $rows[] = [
                date('Y-m-d H:i', (int)$entry['dateline']),
                $this->platform->lang('minos_event_' . $entry['event']),
                (string)$entry['code'],
                (int)$entry['pid'] > 0 ? '#' . (int)$entry['pid'] : '',
            ];
        }
        $html .= self::table($this->platform->lang('minos_acp_log'), [
            'minos_acp_col_time', 'minos_acp_col_event', 'minos_acp_col_code', 'minos_acp_col_post',
        ], $rows, '', $this->platform);
        return $html;
    }

    /**
     * The reports of wrong verdicts: the labels and what became of each, never a text.
     */
    private function reportsTable(Settings $settings, int $now): string
    {
        if (!$this->platform->reportTablesExist()) {
            return '';
        }
        $rows = [];
        foreach ($this->platform->recentReports(self::ROWS) as $report) {
            $category = (string)$report['from_category'];
            $rows[] = [
                '#' . (int)$report['pid'],
                (string)$report['from_label'] . ($category !== '' ? ' (' . $category . ')' : ''),
                (string)$report['to_label'],
                $this->platform->lang('minos_report_status_' . $report['status'])
                    . ((string)$report['error_code'] !== '' ? ' (' . $report['error_code'] . ')' : ''),
                (int)$report['text_at'] > 0
                    ? ['button' => $this->platform->lang('minos_withdraw_button'), 'name' => self::WITHDRAW,
                        'value' => (string)(int)$report['rid'], 'key' => $this->platform->postCode()]
                    : $this->platform->lang('minos_report_no_text'),
                date('Y-m-d H:i', (int)$report['created_at']),
            ];
        }
        $lines = array_merge([$this->platform->lang('minos_acp_reports_desc'),
            $this->platform->lang($settings->reportConsent() ? 'minos_acp_reports_consent_on' : 'minos_acp_reports_consent_off')],
            $this->reportStatus($now));
        return self::table($this->platform->lang('minos_acp_reports'), [
            'minos_acp_col_post', 'minos_acp_col_given', 'minos_acp_col_decided', 'minos_acp_col_status',
            'minos_acp_col_text', 'minos_acp_col_time',
        ], $rows, implode(' ', $lines), $this->platform);
    }

    /**
     * The nearest-rank percentile of sorted values.
     *
     * @param array<int,int> $sorted Ascending.
     * @param int            $p      1–100.
     * @return int|null Null for no values.
     */
    private static function percentile(array $sorted, int $p): ?int
    {
        if ($sorted === []) {
            return null;
        }
        return $sorted[max(1, (int)ceil($p / 100 * count($sorted))) - 1];
    }

    /**
     * A time in seconds as the page shows it.
     */
    private function duration(?int $seconds): string
    {
        if ($seconds === null) {
            return $this->platform->lang('minos_acp_figures_none');
        }
        if ($seconds < 60) {
            return $this->platform->lang('minos_acp_seconds', (string)$seconds);
        }
        return $this->platform->lang('minos_acp_minutes', (string)intdiv($seconds, 60), (string)($seconds % 60));
    }

    /**
     * @param array<int,string> $problems Language keys.
     */
    private function problemList(array $problems): string
    {
        return implode('; ', array_map([$this->platform, 'lang'], $problems));
    }

    private function verdictLabel(string $verdict): string
    {
        $key = 'minos_reason_' . $verdict;
        $label = $this->platform->lang($key);
        return $label === $key ? $verdict : $label;
    }

    /**
     * A table in the ACP's look.
     *
     * @param array<int,string>              $headers  Language keys (none: a two-column list).
     * @param array<int,array<int,mixed>>    $rows     Cells: text, `['url' => …, 'text' => …]`, or a
     *     button that posts one field to this page (`button`, `name`, `value`, `key`).
     */
    private static function table(string $title, array $headers, array $rows, string $description, ?Platform $platform = null): string
    {
        $html = '<div class="border_wrapper"><div class="title">' . self::e($title) . '</div>'
            . '<table class="general" cellspacing="0">';
        $columns = $headers !== [] ? count($headers) : count($rows[0] ?? [1]);
        if ($description !== '') {
            $html .= '<tr><td class="tcat" colspan="' . max(1, $columns) . '">' . self::e($description) . '</td></tr>';
        }
        if ($headers !== [] && $platform !== null) {
            $html .= '<thead><tr>';
            foreach ($headers as $header) {
                $html .= '<th>' . self::e($platform->lang($header)) . '</th>';
            }
            $html .= '</tr></thead>';
        }
        $html .= '<tbody>';
        if ($rows === [] && $platform !== null) {
            $html .= '<tr><td colspan="' . max(1, count($headers)) . '">' . self::e($platform->lang('minos_acp_none')) . '</td></tr>';
        }
        foreach ($rows as $row) {
            $html .= '<tr>';
            foreach ($row as $cell) {
                if (is_array($cell) && isset($cell['button'])) {
                    $cell = '<form method="post" action="index.php?module=tools-' . self::ACTION . '">'
                        . '<input type="hidden" name="my_post_key" value="' . self::e($cell['key']) . '" />'
                        . '<input type="hidden" name="' . self::e($cell['name']) . '" value="' . self::e($cell['value']) . '" />'
                        . '<input type="submit" class="submit_button" value="' . self::e($cell['button']) . '" /></form>';
                } else {
                    $cell = is_array($cell)
                        ? '<a href="' . self::e($cell['url']) . '" target="_blank" rel="noopener">' . self::e($cell['text']) . '</a>'
                        : self::e((string)$cell);
                }
                $html .= '<td>' . $cell . '</td>';
            }
            $html .= '</tr>';
        }
        return $html . '</tbody></table></div><br />';
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}
