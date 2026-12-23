<?php

declare(strict_types=1);

namespace Minos\MyBB;

/**
 * Takes the forum's consent to hand a post's text to human review back (shared rules R6, R7 of
 * client-php's `docs/plugin-behaviour.md`): when the administrator switches it off, before the
 * plugin is deactivated or uninstalled, and for one post when a person asks. Each is queued in
 * {@see ReportTables}, which keeps it until the gateway confirms; {@see ReportSender} sends it.
 * No PHP 8 syntax.
 */
final class Consent
{
    /**
     * The state key ({@see Platform::state}) of what the settings page did not save, for the
     * ACP notice: {@see KEY_KEPT} or {@see CONSENT_KEPT}. The next saved settings clear it.
     */
    public const NOT_SAVED = 'not_saved';
    public const KEY_KEPT = 'key';
    public const CONSENT_KEPT = 'consent';

    /** @var Platform */
    private $platform;

    /** @var ReportSender */
    private $sender;

    public function __construct(Platform $platform, ReportSender $sender)
    {
        $this->platform = $platform;
        $this->sender = $sender;
    }

    /**
     * Before MyBB saves the settings: when they switch the consent off, the withdrawal is
     * stored first. When it cannot be, the consent stays on, so the administrator sees it and
     * saves again; a consent switched off with no withdrawal would be a lost one.
     *
     * @param int $now Unix seconds.
     */
    public function beforeSettingsSaved(int $now): void
    {
        $submitted = $this->platform->input('upsetting');
        if (!is_array($submitted) || !isset($submitted[Settings::REPORT_CONSENT])
            || (string)$submitted[Settings::REPORT_CONSENT] === '1'
            || $this->platform->storedSetting(Settings::REPORT_CONSENT) !== '1') {
            return;
        }
        try {
            $this->withdrawEverything($now);
        } catch (\Throwable $e) {
            $this->platform->submitSetting(Settings::REPORT_CONSENT, '1');
            $this->platform->setState(self::NOT_SAVED, self::CONSENT_KEPT);
            $this->failed($now);
        }
    }

    /**
     * Withdraws one report's text from the review: a person asked. It goes to every gateway the
     * text may have gone to ({@see Platform::placesOfText}).
     *
     * @param int $rid The report.
     * @param int $now Unix seconds.
     * @return bool Whether there was a text to withdraw, and its withdrawal is queued.
     */
    public function withdrawOne(int $rid, int $now): bool
    {
        $report = $this->platform->report($rid);
        if ($report === null || (int)$report['text_at'] === 0) {
            return false;
        }
        $item = (string)$report['item_id'];
        foreach ($this->platform->placesOfText($item) as $place) {
            $this->platform->withdraw(ReportSender::ONE, $item, $place['key_fp'], $place['gateway'], $now);
        }
        $this->platform->forgetRelayedItem($item);
        return true;
    }

    /**
     * Before the plugin is deactivated: its task stops with it, so the withdrawal is tried now,
     * in one request of at most {@see Gateway::TIMEOUT_S} seconds for each address
     * ({@see ReportSender::LAST_CHANCE}). One the gateway does not
     * confirm stays queued and goes out when the plugin is activated again, or is tried once
     * more when it is uninstalled. A forum that never relayed a text and has the consent off
     * sends nothing. It never stops the deactivation.
     *
     * @param int $now Unix seconds.
     * @return bool False when a withdrawal is left unconfirmed: the administrator is to be told.
     */
    public function beforeDeactivation(int $now): bool
    {
        return $this->withdrawNow($now, function (): bool {
            return $this->platform->reportTablesExist()
                && ($this->platform->storedSetting(Settings::REPORT_CONSENT) === '1' || $this->platform->relayed() !== []
                    || $this->platform->openWithdrawals() !== []);
        });
    }

    /**
     * Before the plugin's settings and tables go (shared rule R7): everything is withdrawn, in
     * one request of at most {@see Gateway::TIMEOUT_S} seconds for the address that is
     * set, first, and each other one texts went to ({@see ReportSender::LAST_CHANCE}), while the key is still stored.
     * It never stops the uninstall.
     *
     * With a key set it always asks, also with the consent off, no text recorded as relayed, or
     * without the tables: a restored database may have lost the record, and no later run comes.
     *
     * @param int $now Unix seconds.
     * @return bool False when a withdrawal is left unconfirmed: the administrator is to be told.
     */
    public function beforeUninstall(int $now): bool
    {
        return $this->withdrawNow($now, function (): bool {
            $this->platform->createTables(); // those that are missing
            return true;
        });
    }

    /**
     * Withdraws everything and asks the gateway once, now. What it does not confirm is logged,
     * and never swallowed: the caller tells the administrator.
     *
     * @param callable():bool $needed Whether there is anything to withdraw.
     */
    private function withdrawNow(int $now, callable $needed): bool
    {
        try {
            if ($this->platform->reportTablesExist()) {
                $this->sender->dropVoidWithdrawals($now); // no warning about a key that relayed nothing
            }
            if (!$needed()) {
                return true;
            }
            $this->withdrawEverything($now);
            $this->sender->sendWithdrawals(new Settings($this->platform->settings()), $now, true);
            if ($this->platform->relayed() === [] && $this->platform->openWithdrawals() === []) {
                return true;
            }
            $this->platform->log('withdraw_left', '', 0, $now);
        } catch (\Throwable $e) {
            $this->failed($now);
        }
        return false;
    }

    /**
     * Queues the withdrawal of everything for the current key and address, and for every place a
     * text left for. Every waiting report loses its text.
     */
    private function withdrawEverything(int $now): void
    {
        $settings = new Settings($this->platform->settings());
        $places = $this->platform->relayed();
        if ($settings->keyFingerprint() !== '') {
            $current = ['key_fp' => $settings->keyFingerprint(), 'gateway' => (string)$settings->gatewayUrl()];
            $places = [ReportSender::place($current) => $current] + $places;
        }
        foreach ($places as $place) {
            $this->platform->withdraw(ReportSender::ALL, '', $place['key_fp'], $place['gateway'], $now);
        }
        if ($places === []) {
            $this->platform->dropReportTexts(); // no key, so nothing to ask, but no text stays
        }
    }

    private function failed(int $now): void
    {
        try {
            $this->platform->log('error', 'withdraw', 0, $now);
        } catch (\Throwable $ignored) {
            // The database refuses even this.
        }
    }
}
