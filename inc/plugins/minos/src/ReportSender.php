<?php

declare(strict_types=1);

namespace Minos\MyBB;

/**
 * Sends what waits in {@see ReportTables}, from the plugin's task: withdrawals of the consent
 * whatever the switch (shared rules F3, R6), and reports of wrong verdicts while the plugin is
 * switched on.
 *
 * What an answer to a report means (shared rule R4):
 * - `200` is final, whatever `przekazanie` says; `odrzucone` tells the administrator that the
 *   consented text was lost;
 * - `429`, `408`, any `5xx` (the key store's `503`s too: the key stays, F11), another `2xx` or
 *   no answer: the same report again, after `ponow_za_s`, else after a minute, doubling up to
 *   an hour, until it is 30 days old; the run stops there. The pause of the assessments
 *   ({@see Submitter::PAUSE}) is neither kept nor started: the gateway gives reports a pool of
 *   their own;
 * - anything else is a configuration error: logged by its code, told to the administrator,
 *   never sent again.
 *
 * A withdrawal is kept until the gateway confirms it (`"wycofano": true` in a `200`: a page some
 * proxy serves in its place confirms nothing): the same retries, and an hourly one after a
 * refusal sending again cannot cure. The administrator is told about every one that failed. It
 * goes only under the key it is for, and to the address its texts went to, whatever address is
 * set since ({@see place}). A key another one replaced is withdrawn like a consent. It ends
 * without a confirmation, and the administrator is told what stays at the review, when the
 * gateway does not know the key (`401` `brak_klucza`) and still says so 30 days after it first
 * did; and 30 days after a run first found the key, or the address, gone from the settings. One that covers no
 * text ends with its key ({@see dropVoidWithdrawals}).
 *
 * A run may take minutes, while an administrator withdraws the consent or another run starts:
 * right before each request its row is taken by one conditional `UPDATE` and read afresh, and
 * so are the consent and the switch ({@see sendReport}). No PHP 8 syntax.
 */
final class ReportSender
{
    /** The states of a report and of a withdrawal (stored values, never renamed). */
    public const QUEUED = 'queued';
    public const SENDING = 'sending';
    public const SENT = 'sent';
    public const REFUSED = 'refused';
    public const DONE = 'done';

    /** What a withdrawal takes back: every report of the key (`wszystkie`), or one (`id`). */
    public const ALL = 'wszystkie';
    public const ONE = 'id';

    /** The most requests one run sends of each kind. */
    public const BATCH = 20;

    /**
     * Seconds after which a request on its way has died with its process: far beyond
     * {@see Gateway::TIMEOUT_S}, the longest one lives.
     */
    public const STALE_S = 120;

    /** The most requests of a last chance, one for each address ({@see sendWithdrawals}). */
    public const LAST_CHANCE = 3;

    /** The longest wait kept from a `ponow_za_s`, in seconds. */
    public const MAX_WAIT_S = 86400;

    /** The gateway's code for a key it does not know: such a key can withdraw nothing. */
    public const UNKNOWN_KEY = 'brak_klucza';

    /** In `error_code` (and the log): the withdrawal waits for the key its texts left under. */
    public const OTHER_KEY = 'inny_klucz';

    /** Why a withdrawal ended: the address its texts went to was replaced, and never confirmed. */
    public const OTHER_GATEWAY = 'inny_adres';

    /** Why a withdrawal ends without a confirmation. */
    public const ENDS = [self::UNKNOWN_KEY, self::OTHER_KEY, self::OTHER_GATEWAY];

    /**
     * The state key of the last withdrawal of a text that ended unconfirmed: `['kod' =>` one of
     * {@see ENDS}`, 'at' => moment]`, for the ACP.
     */
    public const WITHDRAW_ENDED = 'withdraw_ended';

    /**
     * The state key of the last `401` `brak_klucza` of the gateway that is set, to a post, a
     * report or a withdrawal: `['key_fp' => fingerprint, 'at' => moment]` ({@see keyIsLocked}).
     */
    public const KEY_REFUSED = 'key_refused';

    /**
     * The state key ({@see Platform::state}) of the last report the gateway refused for good:
     * `['kod' => code, 'at' => moment]`, for the ACP. The next report it takes clears it.
     */
    public const REPORT_REFUSED = 'report_refused';

    /** The state key of the moment the review last refused a consented text for good. */
    public const TEXT_LOST = 'text_lost';

    /** `przekazanie`: the review refused the text for good. */
    private const TEXT_REFUSED = 'odrzucone';

    /** `przekazanie`: the text is not at the review (the contract's table of the `200`). */
    private const NOT_RELAYED = [self::TEXT_REFUSED, 'wylaczone', 'bez_tresci'];

    /** Every `przekazanie` of the contract. */
    private const OUTCOMES = ['przekazane', self::TEXT_REFUSED, 'wylaczone', 'bez_tresci'];

    /** @var Platform */
    private $platform;

    /** @var Gateway */
    private $gateway;

    /** @var int What the caller says the time is ({@see now}). */
    private $base = 0;

    /** @var int The clock when it said so. */
    private $since = 0;

    /** @var bool Whether this run sent a report with its text. */
    private $textSent = false;

    public function __construct(Platform $platform, Gateway $gateway)
    {
        $this->platform = $platform;
        $this->gateway = $gateway;
    }

    /**
     * One run of the task.
     *
     * @param Settings $settings The settings.
     * @param int      $now      Unix seconds: when this step starts, not the task's run.
     */
    public function run(Settings $settings, int $now): void
    {
        $this->startClock($now);
        $ready = false;
        $this->guarded('report', 0, function () use (&$ready): void {
            $ready = $this->platform->reportTablesExist();
        });
        if (!$ready) {
            return; // the files were replaced without an activation
        }
        $this->guarded('retention', 0, function (): void {
            $this->forgetOld();
        });
        $this->guarded('withdraw', 0, function (): void {
            $this->withdrawWhatIsLeft();
        });
        $this->sendWithdrawals($settings, $this->now());
        if ($settings->active()) {
            $this->textSent = false;
            $this->sendReports($settings);
            if ($this->textSent) {
                // One asked for while a text was on its way waited for it, and maybe nothing
                // else will send it: the plugin may have been deactivated meanwhile.
                $this->sendWithdrawals($settings, $this->now());
            }
        }
    }

    /**
     * Sends the withdrawals that are due under the current key.
     *
     * @param Settings $settings   The settings.
     * @param int      $now        Unix seconds.
     * @param bool     $lastChance One request now for the address that is set, first, and for each
     *     other one texts went to (at most {@see LAST_CHANCE}), due or not, and even while a report with a text is on its
     *     way: the plugin is being deactivated or uninstalled, and no later run may come. A
     *     confirmation does not cover that text, so the withdrawal then stays open
     *     ({@see sendWithdrawal}).
     */
    public function sendWithdrawals(Settings $settings, int $now, bool $lastChance = false): void
    {
        $this->startClock($now);
        $key = $settings->keyFingerprint();
        $this->guarded('withdraw', 0, function () use ($settings, $key, $lastChance): void {
            // Everything first: no number of single withdrawals, and no refusal of one, keeps it
            // waiting. Another key would withdraw nothing, so its rows are left for it.
            $open = [self::ALL => [], self::ONE => []];
            foreach ($this->platform->openWithdrawals() as $row) {
                if ($row['key_fp'] !== $key) {
                    $this->waitForItsKey($row);
                    continue;
                }
                // Counted while another address is in this one's place; no usable one is no other.
                $elsewhere = self::isElsewhere($row, $settings);
                if ($elsewhere !== ((int)$row['waits_since'] > 0) && $settings->gatewayUrl() !== null) {
                    $this->platform->updateWithdrawal((int)$row['wid'], ['waits_since' => $elsewhere ? $this->now() : 0]);
                }
                $url = (string)$row['gateway'] !== '' ? (string)$row['gateway'] : $settings->gatewayUrl();
                if ($url !== null) {
                    $open[$row['scope'] === self::ALL ? self::ALL : self::ONE][] = ['url' => $url] + $row;
                }
            }
            $open = array_merge($open[self::ALL], $open[self::ONE]);
            if ($lastChance) {
                // The address that is set first: it is always asked (shared rule R7).
                $set = array_filter($open, static function (array $row) use ($settings): bool {
                    return $row['url'] === $settings->gatewayUrl();
                });
                $open = array_merge($set, array_diff_key($open, $set));
            }
            $sent = 0;
            $done = []; // the addresses that asked to wait, or had their last chance
            foreach ($open as $row) {
                if (isset($done[$row['url']])) {
                    continue;
                }
                if ($sent >= ($lastChance ? self::LAST_CHANCE : self::BATCH)
                    || (!$lastChance && $this->platform->textInFlight($this->now() - self::STALE_S))) {
                    return;
                }
                if (!$this->platform->claimWithdrawal((int)$row['wid'], $this->now(), $this->now() + self::STALE_S, $lastChance)) {
                    continue; // not due, taken by another run, or asked for again meanwhile
                }
                if (!$lastChance && $this->storedGateway()->keyFingerprint() !== $key) {
                    // The key was replaced since this run began (shared rule R5): back as it was.
                    $this->platform->updateWithdrawal((int)$row['wid'], ['retry_at' => 0, 'attempts' => (int)$row['attempts']]);
                    return;
                }
                $sent++;
                $wait = false;
                // Shared rule F6: one that throws is sent again later; the others go on.
                $this->guarded('withdraw', 0, function () use ($row, $settings, $lastChance, &$wait): void {
                    $wait = $this->sendWithdrawal($row, $settings, $lastChance);
                });
                if ($wait || $lastChance) {
                    $done[$row['url']] = true;
                }
            }
        });
    }

    /**
     * Notes, once, that a withdrawal waits for the key its texts left under: another is set, or
     * none. One the gateway refused as unknown keeps that answer, which says more.
     *
     * @param array<string,mixed> $row The withdrawal.
     */
    private function waitForItsKey(array $row): void
    {
        $since = (int)$row['waits_since']; // set already when its address was replaced before
        if ($since > 0 && ($row['error_code'] === self::OTHER_KEY || self::isHopeless($row))) {
            return;
        }
        $this->platform->updateWithdrawal((int)$row['wid'], ['waits_since' => $since > 0 ? $since : $this->now()]
            + (self::isHopeless($row) ? [] : ['error_code' => self::OTHER_KEY]));
        $this->platform->log('withdraw_waits', self::OTHER_KEY, 0, $this->now());
    }

    /**
     * Where a text went, as one value: the key it left under and the address it left for. Only
     * that key at that address can withdraw it.
     *
     * @param array<string,mixed> $row A row with `key_fp` and `gateway`.
     */
    public static function place(array $row): string
    {
        return $row['key_fp'] . ' ' . $row['gateway'];
    }

    /**
     * Whether a withdrawal is for an address another one has replaced.
     *
     * @param array<string,mixed> $row The withdrawal.
     */
    private static function isElsewhere(array $row, Settings $settings): bool
    {
        $url = $settings->gatewayUrl();
        return $url !== null && (string)$row['gateway'] !== '' && $row['gateway'] !== $url;
    }

    /**
     * Notes that the gateway that is set does not know the forum's key ({@see KEY_REFUSED}).
     *
     * @param Settings $settings What the request was sent with.
     * @param int      $status   The answer's HTTP status.
     * @param string   $code     Its `kod`.
     * @param int      $now      Unix seconds.
     */
    public static function noteRefusedKey(Platform $platform, Settings $settings, int $status, string $code, int $now): void
    {
        if ($status === 401 && $code === self::UNKNOWN_KEY) {
            $platform->setState(self::KEY_REFUSED, ['key_fp' => $settings->keyFingerprint(), 'at' => $now]);
        }
    }

    /**
     * Whether a key must not be replaced: texts left under it and no withdrawal of them was
     * confirmed, and only this key can withdraw them (shared rules R6, R7). Not locked is a key
     * that the gateway that is set has once refused as unknown ({@see KEY_REFUSED}), whatever it
     * answered since and wherever the texts went: a forum with a revoked key needs its new one,
     * and the withdrawals go on for the old. A refusal of a replaced address counts for that
     * address alone. A text that left after the refusal locks the key again.
     *
     * @param Platform $platform The forum.
     * @param string   $key      The key's fingerprint.
     */
    public static function keyIsLocked(Platform $platform, string $key): bool
    {
        if ($key === '' || !$platform->reportTablesExist()) {
            return false;
        }
        $noted = $platform->state(self::KEY_REFUSED);
        $everywhere = is_array($noted) && ($noted['key_fp'] ?? null) === $key ? (int)($noted['at'] ?? 0) : 0;
        $refused = [];
        foreach ($platform->openWithdrawals() as $row) {
            $refused[self::place($row)] = max($refused[self::place($row)] ?? 0, (int)$row['refused_at']);
        }
        foreach ($platform->relayed() as $place => $text) {
            if ($text['key_fp'] === $key && $text['at'] > max($everywhere, $refused[$place] ?? 0)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether an open withdrawal can never be confirmed: the gateway does not know its key.
     *
     * @param array<string,mixed> $withdrawal The withdrawal.
     */
    public static function isHopeless(array $withdrawal): bool
    {
        return (int)$withdrawal['http_status'] === 401 && $withdrawal['error_code'] === self::UNKNOWN_KEY
            && (int)$withdrawal['refused_at'] > 0;
    }

    /**
     * Drops the open withdrawals of a key that is not the forum's any more, or for an address
     * another one has replaced, for which no text left the forum, or none since a confirmed
     * withdrawal: there is nothing to take back. One of a place with a text is kept.
     *
     * @param int $now Unix seconds.
     */
    public function dropVoidWithdrawals(int $now): void
    {
        $stored = $this->storedGateway();
        $url = $stored->gatewayUrl();
        $open = $this->platform->openWithdrawals();
        $relayed = $open === [] ? [] : $this->platform->relayed();
        foreach ($open as $row) {
            $current = $row['key_fp'] === $stored->keyFingerprint()
                && ($url === null || in_array($row['gateway'], ['', $url], true));
            if (!$current && !isset($relayed[self::place($row)])) {
                $this->platform->dropWithdrawal((int)$row['wid']);
                $this->platform->log('withdraw_void', '', 0, $now);
            }
        }
    }

    /**
     * Forgets what is 30 days old (shared rule A8), also while the plugin is switched off.
     */
    private function forgetOld(): void
    {
        $cutoff = $this->now() - Task::DECIDED_RETENTION_S;
        $this->platform->pruneReports($cutoff);
        $this->dropVoidWithdrawals($this->now());
        $stored = $this->storedGateway();
        foreach ($this->platform->openWithdrawals() as $row) {
            if ((int)$row['waits_since'] === 0 || (int)$row['waits_since'] >= $cutoff) {
                continue;
            }
            if ($row['key_fp'] !== $stored->keyFingerprint()) {
                // The key is gone from the settings: no request can bring an answer any more.
                $this->end($row, self::OTHER_KEY);
            } elseif (self::isElsewhere($row, $stored)) {
                // Asked for 30 days at an address nobody uses any more.
                $this->end($row, self::OTHER_GATEWAY);
            }
        }
    }

    /**
     * Ends a withdrawal nothing can confirm any more, unconfirmed: what it covers stays at the review, so the
     * administrator is told ({@see WITHDRAW_ENDED}).
     *
     * @param array<string,mixed> $row    The withdrawal.
     * @param string              $reason Why.
     */
    private function end(array $row, string $reason): void
    {
        if (isset($this->platform->relayed()[self::place($row)])) {
            $this->platform->setState(self::WITHDRAW_ENDED, ['kod' => $reason, 'at' => $this->now()]);
        }
        $this->platform->dropWithdrawal((int)$row['wid']);
        $this->platform->log('withdraw_dropped', $reason, 0, $this->now());
        if ($row['scope'] === self::ALL) {
            $this->platform->forgetRelayed((string)$row['key_fp'], [(string)$row['gateway']], $this->now());
        }
    }

    /**
     * While the consent is off, no report holds a text, and every place a text left for has a
     * withdrawal on its way — also when the consent went off without the settings page: a
     * restored database, a change made while the plugin was deactivated, a report that read the
     * consent just before it was switched off (shared rule R6). So has, whatever the consent,
     * every place of a key that another one replaced: a new key is a leaving for the old one (R7).
     */
    private function withdrawWhatIsLeft(): void
    {
        $consent = $this->platform->storedSetting(Settings::REPORT_CONSENT) === '1';
        if (!$consent) {
            $this->platform->dropReportTexts();
        }
        $key = $this->storedGateway()->keyFingerprint();
        $asked = [];
        foreach ($this->platform->openWithdrawals() as $row) {
            if ($row['scope'] === self::ALL) {
                $asked[self::place($row)] = true;
            }
        }
        foreach (array_diff_key($this->platform->relayed(), $asked) as $text) {
            if (!$consent || $text['key_fp'] !== $key) {
                $this->platform->queueWithdrawal(self::ALL, '', $text['key_fp'], $text['gateway'], $this->now());
            }
        }
    }

    /**
     * Sends one withdrawal and records the answer.
     *
     * @param array<string,mixed> $row The withdrawal, taken by this run, with the `url` it goes to.
     * @return bool Whether to send this gateway nothing more in this run.
     */
    private function sendWithdrawal(array $row, Settings $settings, bool $lastChance): bool
    {
        $wid = (int)$row['wid'];
        $started = $this->now();
        $inFlight = $this->platform->textInFlight($started - self::STALE_S);
        $relayed = $this->platform->lastRelayed();
        $all = $row['scope'] === self::ALL;
        $answer = $this->gateway->tell((string)$row['url'], Gateway::WITHDRAWAL_PATH,
            (string)$settings->apiKey(), $all ? ['wszystkie' => true] : ['id' => (string)$row['item_id']]);
        $confirmed = $answer['status'] === 200 && ($answer['data']['wycofano'] ?? null) === true;
        if ($confirmed && ($inFlight || $this->platform->textInFlight($this->now() - self::STALE_S)
            || $this->platform->lastRelayed() > $relayed)) {
            // A text on its way at any moment of this request, also one that was answered before
            // it, may have reached the review after this: asked for again once it has, by the run
            // that sent it, whose clock may read an earlier second than this process's.
            // So due at any moment, not from now: a deactivated plugin has no later run.
            $this->platform->updateWithdrawal($wid, ['retry_at' => 0, 'http_status' => 200, 'error_code' => '']);
            $this->platform->log('withdraw_retry', 'tekst_w_drodze', 0, $this->now());
            return true;
        }
        if ($confirmed) {
            $this->platform->updateWithdrawal($wid, ['status' => self::DONE, 'handled_at' => $this->now(), 'error_code' => '']);
            if ($all) {
                $this->platform->forgetRelayed((string)$row['key_fp'], [(string)$row['gateway'], (string)$row['url']], $started);
            }
            $this->platform->log('withdrawn', '', 0, $this->now());
            return false;
        }
        $wait = $answer['status'] === 200 || self::retryable($answer['status']);
        if ($answer['kod'] !== $row['error_code']) {
            // Once for each new reason: an hourly repeat would push everything else out.
            $this->platform->log($wait ? 'withdraw_retry' : 'withdraw_refused', $answer['kod'], 0, $this->now());
        }
        $unknown = $answer['status'] === 401 && $answer['kod'] === self::UNKNOWN_KEY;
        if ($row['url'] === $settings->gatewayUrl()) {
            self::noteRefusedKey($this->platform, $settings, $answer['status'], $answer['kod'], $this->now());
        }
        $refusedAt = (int)$row['refused_at'];
        if ($refusedAt === 0 && $unknown) {
            $refusedAt = $this->now();
        }
        if ($unknown && !$lastChance && $refusedAt < $this->now() - Task::DECIDED_RETENTION_S) {
            // Unknown for 30 days, and now. After any other last answer a `200` may still come.
            $this->end($row, self::UNKNOWN_KEY);
            return true;
        }
        $this->platform->updateWithdrawal($wid, [
            // A key lost for a time comes back; any other refusal waits for a person.
            'retry_at' => $this->now() + ($wait || $unknown ? self::pause($answer['ponow_za_s'], (int)$row['attempts'] + 1) : Submitter::MAX_BACKOFF_S),
            'http_status' => $answer['status'], 'error_code' => $answer['kod'], 'refused_at' => $refusedAt,
        ]);
        return $wait || $unknown;
    }

    /**
     * Sends the reports that are due, until one answer asks to wait or the plugin is switched
     * off.
     */
    private function sendReports(Settings $settings): void
    {
        $this->guarded('report', 0, function () use ($settings): void {
            foreach ($this->platform->dueReports($this->now(), $this->now() - self::STALE_S, self::BATCH) as $report) {
                $stop = false;
                // Shared rule F6: one that throws is logged and sent again later; the others go on.
                $this->guarded('report', (int)$report['pid'], function () use ($report, $settings, &$stop): void {
                    $stop = $this->sendReport((int)$report['rid'], $settings);
                });
                if ($stop) {
                    return;
                }
            }
        });
    }

    /**
     * Sends one report and records the answer.
     *
     * The order guards the consent. The report is taken and marked as on its way with its text
     * first, so a withdrawal asked for from then on waits for it; only then are the report, the
     * switch, the key and the consent read from the database. A text deleted, a consent withdrawn,
     * a key replaced or a plugin switched off before that moment is seen here; after it, the
     * withdrawal is sent after this request.
     *
     * @return bool Whether to stop the run.
     */
    private function sendReport(int $rid, Settings $settings): bool
    {
        $started = $this->now();
        if (!$this->platform->claimReport($rid, $started, $started - self::STALE_S)) {
            return false; // another run took it, or it is gone
        }
        $report = $this->platform->report($rid);
        if ($report === null) {
            return false;
        }
        $attempts = (int)$report['attempts'];
        if ($this->platform->storedSetting(Settings::ENABLED) !== '1' || $this->platform->state(Task::SWITCHED_OFF) !== null
            || $this->platform->state(Installer::LEAVING) !== null || $this->gatewayReplaced($settings)) {
            $this->platform->updateReport($rid, $started, ['status' => self::QUEUED, 'text_out' => 0, 'attempts' => $attempts - 1]);
            // Switched off or deactivated meanwhile, or this run's key or address is not the forum's
            // any more: it waits (shared rules F3, R7).
            return true;
        }
        $key = $settings->keyFingerprint();
        $url = (string)$settings->gatewayUrl();
        $text = (string)$report['assessed_text'];
        if ($text !== '' && ($this->platform->storedSetting(Settings::REPORT_CONSENT) !== '1'
            || !hash_equals((string)$report['text_sha256'], hash('sha256', $text)))) {
            // No consent now, or not the text that was assessed: labels only.
            $text = '';
            $this->platform->updateReport($rid, $started, ['assessed_text' => '', 'text_out' => 0]);
        }
        if ($text !== '') {
            // Before the request: with no answer, or a process that dies, the text counts as
            // relayed, and has to be withdrawn.
            $this->platform->markRelayed($key, $url, $rid, $started);
            $this->platform->updateReport($rid, $started, ['key_fp' => $key, 'gateway' => $url, 'text_at' => $started]);
            $this->textSent = true;
        }

        $answer = $this->gateway->tell($url, Gateway::REPORT_PATH,
            (string)$settings->apiKey(), self::body($report, $text));

        self::noteRefusedKey($this->platform, $settings, $answer['status'], $answer['kod'], $this->now());
        $final = $answer['status'] === 200;
        $outcome = $final && in_array($answer['data']['przekazanie'] ?? null, self::OUTCOMES, true)
            ? (string)$answer['data']['przekazanie'] : '';
        if ($text !== '') {
            // The gateway checks a report before it relays the text, so its own `4xx` relayed
            // nothing; any other answer may have.
            $refused = $answer['status'] >= 400 && $answer['status'] < 500 && $answer['kod'] !== 'http_' . $answer['status'];
            if ($refused || in_array($outcome, self::NOT_RELAYED, true)) {
                $this->platform->unmarkRelayed($rid, $started);
                $this->platform->updateReport($rid, $started, ['key_fp' => (string)$report['key_fp'],
                    'gateway' => (string)$report['gateway'], 'text_at' => (int)$report['text_at']]);
            } else {
                $this->platform->mergeRelayed($key, $url, $rid, $started);
                $this->platform->reopenWithdrawnSince((string)$report['item_id'], $key, $url, $started, $this->now());
            }
        }

        $pid = (int)$report['pid'];
        if ($final) {
            $this->platform->updateReport($rid, $started, ['status' => self::SENT, 'outcome' => $outcome,
                'error_code' => '', 'assessed_text' => '', 'text_out' => 0]);
            $this->platform->setState(self::REPORT_REFUSED, null);
            if ($outcome === self::TEXT_REFUSED) {
                $this->platform->log('text_lost', self::TEXT_REFUSED, $pid, $this->now());
                $this->platform->setState(self::TEXT_LOST, $this->now());
            }
            return false;
        }
        if (self::retryable($answer['status'])) {
            // Only these columns: a withdrawal may have deleted the text meanwhile.
            $this->platform->updateReport($rid, $started, ['status' => self::QUEUED, 'text_out' => 0,
                'error_code' => $answer['kod'], 'retry_at' => $this->now() + self::pause($answer['ponow_za_s'], $attempts)]);
            if ($answer['kod'] !== $report['error_code']) {
                $this->platform->log('report_retry', $answer['kod'], $pid, $this->now());
            }
            return true;
        }
        $this->platform->updateReport($rid, $started, ['status' => self::REFUSED, 'error_code' => $answer['kod'],
            'assessed_text' => '', 'text_out' => 0]);
        $this->platform->log('report_refused', $answer['kod'], $pid, $this->now());
        $this->platform->setState(self::REPORT_REFUSED, ['kod' => $answer['kod'], 'at' => $this->now()]);
        return false;
    }

    /**
     * Whether the administrator has replaced the key or the gateway's address since this run
     * loaded its settings. A text sent under the old key could be withdrawn only under it.
     */
    private function gatewayReplaced(Settings $settings): bool
    {
        $stored = $this->storedGateway();
        return $stored->keyFingerprint() !== $settings->keyFingerprint() || $stored->gatewayUrl() !== $settings->gatewayUrl();
    }

    /** The key and the gateway's address as the database holds them now. */
    private function storedGateway(): Settings
    {
        return new Settings([
            Settings::API_KEY     => $this->platform->storedSetting(Settings::API_KEY),
            Settings::GATEWAY_URL => $this->platform->storedSetting(Settings::GATEWAY_URL),
        ]);
    }

    /**
     * The request of a report (the contract's `POST /api/v1/b2b/zgloszenia`; shared rule R2).
     *
     * @param array<string,mixed> $report The report.
     * @param string              $text   The consented text, or '' for none.
     * @return array<string,mixed>
     */
    private static function body(array $report, string $text): array
    {
        $body = [
            'id'       => (string)$report['item_id'],
            'wersja'   => (string)$report['wersja'] !== '' ? (string)$report['wersja'] : null,
            'zwrocona' => ['kwalifikacja' => (string)$report['from_label'],
                'kategoria' => (string)$report['from_category'] !== '' ? (string)$report['from_category'] : null],
            'poprawna' => ['kwalifikacja' => (string)$report['to_label'], 'kategoria' => null],
        ];
        if ((string)$report['profile'] !== '') {
            $body['profil'] = (string)$report['profile'];
        }
        return $text === '' ? $body : $body + ['zgoda' => true, 'tekst' => $text];
    }

    /**
     * Whether an answer that is not final leaves the same request worth sending again.
     *
     * @param int $status The HTTP status; 0 for no answer.
     */
    private static function retryable(int $status): bool
    {
        return $status === 0 || $status === 408 || $status === 429 || $status >= 500 || ($status > 200 && $status < 300);
    }

    /**
     * Seconds to wait: `ponow_za_s`, else a backoff doubling from a minute to an hour.
     */
    private static function pause(?int $retryS, int $attempts): int
    {
        return $retryS !== null ? max(1, min(self::MAX_WAIT_S, $retryS))
            : min(Submitter::MAX_BACKOFF_S, Submitter::BACKOFF_S * (2 ** min(10, max(0, $attempts - 1))));
    }

    /**
     * Does a step that must not stop what follows: its failure is logged by step and post id,
     * never by its message, which may hold a text.
     */
    private function guarded(string $step, int $pid, callable $work): void
    {
        try {
            $work();
        } catch (\Throwable $e) {
            try {
                $this->platform->log('error', $step, $pid, $this->now());
            } catch (\Throwable $ignored) {
                // The database refuses even this; the rows wait as they are.
            }
        }
    }

    private function startClock(int $now): void
    {
        $this->base = $now;
        $this->since = $this->platform->clock();
    }

    /**
     * The time now, not when the run began: it is compared with what other requests record
     * while this one waits for the gateway.
     */
    private function now(): int
    {
        return $this->base + max(0, $this->platform->clock() - $this->since);
    }
}
