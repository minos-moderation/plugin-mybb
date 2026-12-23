<?php

declare(strict_types=1);

namespace Minos\MyBB;

/**
 * The plugin's life in MyBB's plugin list: `_info`, `_install`, `_is_installed`,
 * `_uninstall`, `_activate`, `_deactivate`.
 *
 * - Install: the plugin's tables, the settings group "Minos" (Polish titles), the task
 *   (switched off until activation).
 * - Activate: refreshes the settings' texts (the webhook address in them follows `bburl`)
 *   without touching their values, and switches the task on. Deactivate switches it off,
 *   after it tried to withdraw the consent to human review ({@see Consent}).
 * - Uninstall: withdraws that consent in one request of at most 10 seconds, whatever the
 *   answer removes the settings and the task and asks whether to drop the tables too —
 *   "No" keeps the history and the originals of censored posts.
 *
 * Setting titles live in the database, rendered in Polish at install and activation, not
 * in `$l['setting_minos_…']` keys: MyBB's settings page would prefer such a key and could
 * not fill in the webhook address. No PHP 8 syntax.
 */
final class Installer
{
    /** The plugin's version (MyBB's plugin list; the zip's name). */
    public const VERSION = '0.1.1';

    /** The task's schedule: every 5 minutes. */
    public const TASK_MINUTES = '0,5,10,15,20,25,30,35,40,45,50,55';

    /** The request input a masked setting posts its new value under. */
    public const SECRET_INPUT = 'minos_secret_input';

    /** The request input that asks to clear a masked setting. */
    public const SECRET_CLEAR = 'minos_secret_clear';

    /**
     * The state key ({@see Platform::state}) of the moment a deactivation began, kept until the
     * next activation. A run of the task that MyBB had already started takes the plugin for
     * switched off while it is there, and only {@see activate} removes it.
     */
    public const LEAVING = 'leaving';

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
     * `minos_info()`.
     *
     * @return array<string,string> MyBB's plugin information.
     */
    public function info(): array
    {
        return [
            'name'          => $this->platform->lang('minos_name'),
            'description'   => $this->platform->lang('minos_description',
                htmlspecialchars(Settings::webhookUrl($this->platform->boardUrl()), ENT_QUOTES, 'UTF-8')),
            'website'       => 'https://github.com/minos-moderation/plugin-mybb',
            'author'        => 'INPERITIA',
            'authorsite'    => 'https://github.com/minos-moderation',
            'version'       => self::VERSION,
            'compatibility' => '18*',
            'codename'      => Platform::CODENAME,
        ];
    }

    /**
     * `minos_install()`.
     */
    public function install(): void
    {
        $this->platform->createTables();
        $this->platform->saveSettings($this->group(), $this->settings());
        $this->platform->saveTask($this->task(0));
    }

    /**
     * `minos_is_installed()`.
     *
     * @return bool Whether the settings group exists.
     */
    public function isInstalled(): bool
    {
        return $this->platform->settingsInstalled();
    }

    /**
     * `minos_uninstall()`. On the first (GET) request it asks about the tables and the ACP
     * ends the request; the answer comes back as a POST, with `no` for "No".
     *
     * Before anything goes, the consent is withdrawn while the key is still stored (shared rule
     * R7). When the gateway does not confirm it, MyBB's own message about the uninstall says so.
     *
     * @param int|null $now Unix seconds (now by default).
     */
    public function uninstall(?int $now = null): void
    {
        if ($this->platform->requestMethod() !== 'post') {
            $this->platform->acpConfirm(
                'index.php?module=config-plugins&action=deactivate&uninstall=1&plugin=' . Platform::CODENAME,
                htmlspecialchars($this->platform->lang('minos_uninstall_question'), ENT_QUOTES, 'UTF-8'),
                $this->platform->lang('minos_uninstall_title'));
            return;
        }
        if (!$this->consent->beforeUninstall($now ?? time())) {
            $this->platform->addToUninstalledMessage(
                htmlspecialchars($this->platform->lang('minos_uninstall_not_withdrawn'), ENT_QUOTES, 'UTF-8'));
        }
        $this->platform->removeSettings();
        $this->platform->removeTask();
        $this->platform->removeState([self::LEAVING, Task::SWITCHED_OFF, Submitter::REFUSAL, Submitter::PAUSE,
            Submitter::FOREIGN, Receiver::REJECTED, ReportSender::REPORT_REFUSED, ReportSender::TEXT_LOST,
            ReportSender::WITHDRAW_ENDED, ReportSender::KEY_REFUSED, Consent::NOT_SAVED]);
        if ($this->platform->input('no') === null) {
            $this->platform->dropTables();
        }
    }

    /**
     * `minos_activate()`. It ends what {@see deactivate} began, before the task may run again.
     *
     * @param int|null $now Unix seconds (now by default).
     */
    public function activate(?int $now = null): void
    {
        $this->platform->createTables(); // tables kept by an earlier uninstall are reused
        $this->platform->saveSettings($this->group(), $this->settings());
        if ($this->platform->state(self::LEAVING) !== null) {
            // A run that overlapped the deactivation may have cleared the mark (shared rule F9).
            $this->markSwitchedOff($now ?? time());
            $this->platform->setState(self::LEAVING, null);
        }
        $this->platform->saveTask($this->task(1));
        $this->platform->setTaskEnabled(true);
    }

    /**
     * `minos_deactivate()`: switches the task off, and disables the key and secret fields —
     * without the plugin's hooks a typed value would be dropped silently on save, so the
     * page says so instead. Activation restores them. It also notes that the plugin was off,
     * so the task's first run after activation sends again what was waiting
     * ({@see Task::run}).
     *
     * The order matters, because the withdrawal may wait 10 seconds for the gateway while MyBB
     * still counts the plugin as active: the task goes off first, so that no run starts; then
     * {@see LEAVING} holds back the one that had already started; only then is the consent
     * withdrawn. No text leaves after the withdrawal (shared rules R6, R7).
     *
     * MyBB's uninstall calls this function too, before `minos_uninstall()`, on the request that
     * only asks its question as well: asking changes nothing, and the uninstall itself
     * withdraws the consent, once.
     *
     * @param int|null $now Unix seconds (now by default).
     */
    public function deactivate(?int $now = null): void
    {
        // As `plugins.php` reads it: `get_input('uninstall') == 1`, where an array is ''.
        $uninstall = $this->platform->input('uninstall');
        $uninstalling = is_scalar($uninstall) && $uninstall == 1;
        if ($uninstalling && $this->platform->requestMethod() !== 'post') {
            return;
        }
        $this->platform->setTaskEnabled(false);
        $this->platform->setState(self::LEAVING, $now ?? time());
        $this->markSwitchedOff($now ?? time());
        if (!$uninstalling && !$this->consent->beforeDeactivation($now ?? time())) {
            $this->platform->addToDeactivatedMessage(
                htmlspecialchars($this->platform->lang('minos_deactivate_not_withdrawn'), ENT_QUOTES, 'UTF-8'));
        }
        foreach (Settings::SECRET_NAMES as $name) {
            $this->platform->setOptionscode($name, self::maskedInput($name, $this->platform->lang('minos_secret_inactive')));
        }
    }

    /**
     * Notes that the plugin is off, unless that is noted already: what waits is sent again once
     * it is on.
     */
    private function markSwitchedOff(int $now): void
    {
        if ($this->platform->state(Task::SWITCHED_OFF) === null) {
            $this->platform->setState(Task::SWITCHED_OFF, $now);
        }
    }

    /**
     * The settings group.
     *
     * @return array{title:string,description:string}
     */
    public function group(): array
    {
        return [
            'title'       => $this->platform->lang('minos_group_title'),
            'description' => $this->platform->lang('minos_group_desc', Settings::webhookUrl($this->platform->boardUrl())),
        ];
    }

    /**
     * The settings, in display order, with their defaults.
     *
     * @return array<string,array{title:string,description:string,optionscode:string,value:string}>
     */
    public function settings(): array
    {
        $select = function (string $name, array $options): string {
            $lines = ['select'];
            foreach ($options as $value) {
                $lines[] = $value . '=' . $this->platform->lang('minos_setting_' . $name . '_' . str_replace('-', '_', $value));
            }
            return implode("\n", $lines);
        };
        $definitions = [
            // A fresh install starts switched off: on before a key and secret are stored,
            // every new post would get the failure mode.
            Settings::ENABLED         => ['enabled', 'onoff', '0'],
            Settings::GATEWAY_URL     => ['gateway_url', 'text', Settings::DEFAULT_GATEWAY_URL],
            Settings::API_KEY         => ['api_key', self::maskedInput(Settings::API_KEY), ''],
            Settings::WEBHOOK_SECRET  => ['webhook_secret', self::maskedInput(Settings::WEBHOOK_SECRET), ''],
            Settings::PROFILE         => ['profile', $select('profile', Settings::PROFILES), Settings::PROFILES[0]],
            Settings::FAILURE_MODE    => ['failure_mode', $select('failure_mode', [Settings::FAIL_CLOSED, Settings::FAIL_OPEN]), Settings::FAIL_CLOSED],
            Settings::TIMEOUT_MIN     => ['timeout', 'numeric' . "\nmin=" . Settings::DEFAULT_TIMEOUT_MIN . "\nmax=" . Settings::MAX_TIMEOUT_MIN,
                (string)Settings::DEFAULT_TIMEOUT_MIN],
            Settings::CENSORED        => ['censored', $select('censored', [Settings::PUBLISH, Settings::QUEUE]), Settings::PUBLISH],
            Settings::BLOCKED         => ['blocked', $select('blocked', [Settings::QUEUE, Settings::SOFT_DELETE]), Settings::QUEUE],
            // MyBB notifies subscribers only of a post visible at once (A4).
            Settings::NOTIFY_SUBSCRIBERS => ['notify_subscribers', 'yesno', '1'],
            Settings::FORUMS          => ['forums', 'forumselect', '-1'],
            Settings::SKIP_MODERATORS => ['skip_moderators', 'yesno', '1'],
            // Shared rule R3: only a person switches it on, never an install or an update.
            Settings::REPORT_CONSENT  => ['report_consent', 'yesno', '0'],
        ];
        $settings = [];
        foreach ($definitions as $name => [$short, $optionscode, $value]) {
            $settings[$name] = [
                'title'       => $this->platform->lang('minos_setting_' . $short),
                'description' => $this->platform->lang('minos_setting_' . $short . '_desc'),
                'optionscode' => $optionscode,
                'value'       => $value,
            ];
        }
        return $settings;
    }

    /**
     * The `optionscode` of a secret setting: MyBB's `php` type, whose code the settings
     * page evaluates as a double-quoted string. It renders an EMPTY password field named
     * outside `upsetting[...]`, so MyBB never prints the stored value into the page (its
     * own `passwordbox` type would, in the `value` attribute) and never saves the field by
     * itself; {@see Admin::onSettingsChange} moves a typed value into place. This holds
     * even while the plugin is deactivated and its hooks are not loaded. MyBB also refuses
     * to open its raw "Edit setting" page for a `php` setting, so the ACP has no page that
     * prints the value.
     *
     * @param string      $name     The setting.
     * @param string|null $disabled A note that replaces the field's use: the field is
     *     disabled (the plugin is deactivated) and the note says why.
     * @return string The optionscode.
     */
    public static function maskedInput(string $name, ?string $disabled = null): string
    {
        $input = '<input type=\"password\" name=\"' . self::SECRET_INPUT . '[' . $name
            . ']\" value=\"\" class=\"text_input\" autocomplete=\"new-password\"';
        if ($disabled === null) {
            return "php\n" . $input . ' />';
        }
        // The note goes into a string MyBB evaluates in double quotes: no `"`, `\` or `$`.
        $note = addcslashes(htmlspecialchars($disabled, ENT_QUOTES, 'UTF-8'), '"\\$');
        return "php\n" . $input . ' disabled=\"disabled\" /> <em>' . $note . '</em>';
    }

    /**
     * @return array{title:string,description:string,minute:string,enabled:int}
     */
    private function task(int $enabled): array
    {
        return [
            'title'       => $this->platform->lang('minos_task_title'),
            'description' => $this->platform->lang('minos_task_desc'),
            'minute'      => self::TASK_MINUTES,
            'enabled'     => $enabled,
        ];
    }
}
