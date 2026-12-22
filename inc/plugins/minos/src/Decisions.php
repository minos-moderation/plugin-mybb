<?php

declare(strict_types=1);

namespace Minos\MyBB;

/**
 * Sees a moderator decide against a verdict the plugin holds, and queues the report (shared
 * rules R1, R2, R3, R5 of client-php's `docs/plugin-behaviour.md`); {@see ReportSender} sends it.
 *
 * MyBB 1.8.41 changes a post's visibility for every page of a moderator — the ModCP's and the
 * ACP's moderation queues, `moderation.php` (inline tools and custom ones), `editpost.php` — in
 * one class, `Moderation`, whose `class_moderation_*` hooks this hears:
 * - approved or restored → `bezpieczne`;
 * - unapproved, soft-deleted, or deleted for good while it was visible or held →
 *   `zablokowane`. One already soft-deleted was decided then.
 *
 * Reported: `bezpieczne` on a post the gateway blocked, and `zablokowane` on one it let through
 * (`bezpieczne` or `ocenzurowane`), unless only the beginning of the post was assessed (rule
 * S4a: that is no verdict on the post).
 *
 * Whose: the signed-in user's, who moderates the post's forum and did not write it. Never the
 * plugin's own step, a scheduled task's, or a page's that deletes posts for another reason — with
 * a user, a forum or a ban ({@see Platform::personDecides}, {@see onUserPurged}). A thread hidden
 * with other visible posts in it is a decision about the thread, not one per post.
 *
 * Once per decision: the label is remembered in the post's row (`decided`), so the same one
 * again reports nothing (a soft-deleted post deleted for good), and a reversal is a new
 * decision. No PHP 8 syntax.
 */
final class Decisions
{
    /** The labels a decision gives (wire values). */
    public const SAFE = 'bezpieczne';
    public const BLOCKED = 'zablokowane';

    /** The verdicts that let a post through. */
    private const LET_THROUGH = [self::SAFE, 'ocenzurowane'];

    /** @var Platform */
    private $platform;

    /** @var Applier */
    private $applier;

    /** @var array<int,bool> Users whose every post is being deleted in this request. */
    private $purged = [];

    public function __construct(Platform $platform, Applier $applier)
    {
        $this->platform = $platform;
        $this->applier = $applier;
    }

    /**
     * `class_moderation_approve_posts`, `_restore_posts`, `_unapprove_posts`,
     * `_soft_delete_posts`: MyBB names the replies it changed, after the change.
     *
     * @param mixed  $pids  The posts.
     * @param string $label {@see SAFE} or {@see BLOCKED}.
     * @param int    $now   Unix seconds.
     */
    public function onPosts($pids, string $label, int $now): void
    {
        foreach ($this->listening() ? (array)$pids : [] as $pid) {
            $this->decided((int)$pid, $label, $now);
        }
    }

    /**
     * `class_moderation_approve_threads`, `_restore_threads`, `_unapprove_threads`,
     * `_soft_delete_threads`: the thread and its first post were changed.
     *
     * @param mixed  $tids  The threads.
     * @param string $label {@see SAFE} or {@see BLOCKED}.
     * @param int    $now   Unix seconds.
     */
    public function onThreads($tids, string $label, int $now): void
    {
        foreach ($this->listening() ? (array)$tids : [] as $tid) {
            $this->guarded(0, $now, function () use ($tid, $label, $now): void {
                $thread = $this->platform->threadForDecision((int)$tid);
                if ($thread !== null && ($label === self::SAFE || !$thread['others'])) {
                    $this->decided($thread['pid'], $label, $now);
                }
            });
        }
    }

    /**
     * `class_moderation_delete_post_start`: a post is about to be deleted for good.
     *
     * @param mixed $pid The post.
     * @param int   $now Unix seconds.
     */
    public function onPostDeletion($pid, int $now): void
    {
        if (!$this->listening()) {
            return;
        }
        $this->guarded((int)$pid, $now, function () use ($pid, $now): void {
            $post = $this->platform->post((int)$pid);
            if ($post !== null && $post['visible'] !== -1) {
                $this->decided($post['pid'], self::BLOCKED, $now);
            }
        });
    }

    /**
     * `class_moderation_delete_thread_start`: a thread is about to be deleted for good.
     *
     * @param mixed $tid The thread.
     * @param int   $now Unix seconds.
     */
    public function onThreadDeletion($tid, int $now): void
    {
        if (!$this->listening()) {
            return;
        }
        $this->guarded(0, $now, function () use ($tid, $now): void {
            $thread = $this->platform->threadForDecision((int)$tid);
            if ($thread !== null && $thread['visible'] !== -1 && !$thread['others']) {
                $this->decided($thread['pid'], self::BLOCKED, $now);
            }
        });
    }

    /**
     * `datahandler_user_delete_posts`: everything these users wrote goes ("Purge Spammer", a
     * deleted account) — a decision about the person, not about each post.
     *
     * @param mixed $handler MyBB's `UserDataHandler`, whose `delete_uids` is a comma list.
     */
    public function onUserPurged($handler): void
    {
        $uids = is_object($handler) ? ($handler->delete_uids ?? '') : '';
        foreach (is_array($uids) ? $uids : explode(',', (string)$uids) as $uid) {
            $this->purged[(int)$uid] = true;
        }
    }

    /**
     * Whether a decision made now is one to look at. Switched off, the plugin takes none up
     * (shared rule F3).
     */
    private function listening(): bool
    {
        return $this->platform->personDecides() && (new Settings($this->platform->settings()))->enabled();
    }

    /**
     * A person gave a post a label: queues the report when a moderator gave it against the
     * verdict. In the moderator's own request, so a failure is logged and never reaches it.
     */
    private function decided(int $pid, string $label, int $now): void
    {
        $this->guarded($pid, $now, function () use ($pid, $label, $now): void {
            $row = $this->platform->pending($pid);
            // A table without the column is one an update has not been activated on.
            if ($row === null || !isset($row['decided']) || !$this->platform->reportTablesExist()) {
                return;
            }
            $given = (string)$row['verdict'];
            if ($given !== self::BLOCKED && !in_array($given, self::LET_THROUGH, true)) {
                return; // no verdict: a timeout, `nieocenione`, a post not sent
            }
            $post = $this->platform->post($pid);
            $user = $this->platform->currentUserId();
            if ($post === null || $post['uid'] === $user || isset($this->purged[$post['uid']])
                || !$this->platform->isModerator($post['fid'], $user)) {
                return;
            }
            $before = (string)$row['decided'];
            if (!$this->platform->claimDecision($pid, (int)$row['rev'], $before, $label)) {
                return; // the same decision again
            }
            if ($label === self::SAFE ? $given !== self::BLOCKED : $given === self::BLOCKED || (int)$row['truncated'] === 1) {
                return; // it agrees with the verdict, or the verdict was not about the whole post
            }
            try {
                $this->platform->addReport($this->report($row, $post, $label), $now);
            } catch (\Throwable $e) {
                // Not reported after all: the same decision may be, when it is seen again.
                $this->platform->claimDecision($pid, (int)$row['rev'], $label, $before);
                throw $e;
            }
        });
    }

    /**
     * What a report carries (shared rule R2): nothing about the author or the moderator.
     *
     * @param array<string,mixed> $row  The post's row.
     * @param array<string,mixed> $post The post ({@see Platform::post}).
     * @return array<string,int|string>
     */
    private function report(array $row, array $post, string $label): array
    {
        $settings = new Settings($this->platform->settings());
        $categories = array_filter(explode(',', (string)$row['categories']), static function (string $name): bool {
            return preg_match('/^[a-z0-9_]{1,40}\z/', $name) === 1;
        });
        sort($categories, SORT_STRING);
        // A deactivation has just deleted every waiting text, and nothing would send this one.
        $keep = $this->platform->storedSetting(Settings::REPORT_CONSENT) === '1' && $this->platform->state(Installer::LEAVING) === null;
        $text = $keep ? $this->assessedText($row, $post) : '';
        return [
            'pid'           => (int)$row['pid'],
            'item_id'       => Submitter::itemId((int)$row['pid'], (int)$row['rev']),
            'wersja'        => (string)$row['wersja'],
            'from_label'    => (string)$row['verdict'],
            'from_category' => (string)($categories[0] ?? ''),
            'to_label'      => $label,
            // A post sent before the plugin kept its profile: the one set now.
            'profile'       => (string)$row['sent_profile'] !== '' ? (string)$row['sent_profile'] : (string)$settings->profile(),
            'assessed_text' => $text,
            'text_sha256'   => $text === '' ? '' : hash('sha256', $text),
        ];
    }

    /**
     * The text that was assessed (shared rule A1), when the forum still has it: the post as it
     * is, or the original of one published masked. An edited post has it no more.
     *
     * @param array<string,mixed> $row
     * @param array<string,mixed> $post
     */
    private function assessedText(array $row, array $post): string
    {
        try {
            $text = $this->applier->sentText($row, $post);
            if ($text === null && (string)$row['original_text'] !== '') {
                $text = $this->applier->sentText($row, ['message' => (string)$row['original_text']] + $post);
            }
            return (string)$text;
        } catch (\Throwable $e) {
            return ''; // the report goes without it
        }
    }

    private function guarded(int $pid, int $now, callable $work): void
    {
        try {
            $work();
        } catch (\Throwable $e) {
            try {
                $this->platform->log('error', 'report', $pid, $now);
            } catch (\Throwable $ignored) {
                // The database refuses even this; the moderator's action goes on.
            }
        }
    }
}
