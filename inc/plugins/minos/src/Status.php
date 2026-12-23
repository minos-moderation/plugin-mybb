<?php

declare(strict_types=1);

namespace Minos\MyBB;

/**
 * The states of a row in `PREFIX_minos_pending`, one row per post the plugin held.
 *
 * Stored values of the plugin's own table (English, like the code); the gateway's wire
 * strings (`bezpieczne`, `nieocenione`…) are kept separately, in the `verdict` column.
 */
final class Status
{
    /** Accepted by the gateway (202); waiting for the webhook. */
    public const PENDING = 'pending';

    /** Not accepted yet (429, 503, no answer); the task sends it again at `retry_at`. */
    public const RETRY = 'retry';

    /** Claimed by one webhook delivery or one task run, so no other applies it too. */
    public const APPLYING = 'applying';

    /**
     * Approved as written — by a verdict, or by the failure mode in `fail-open`, which the
     * row marks with `auto_published = 1`: a verdict that comes later is still applied
     * while nobody has touched the post ({@see Applier::late}).
     */
    public const PUBLISHED = 'published';

    /** Approved with the gateway's masked text; the original is in `original_text`. */
    public const CENSORED = 'censored';

    /** Left in MyBB's moderation queue for a human. */
    public const HELD = 'held';

    /** Soft-deleted (`zablokowane` with the soft-delete setting). */
    public const DELETED = 'deleted';

    /** A human (or an edit) acted on the post first; the verdict was not applied. */
    public const SUPERSEDED = 'superseded';

    /** The post no longer exists. */
    public const GONE = 'gone';

    /** Rows still waiting for an answer: a delivery for them is applied. */
    public const OPEN = [self::PENDING, self::RETRY];

    /** Reasons recorded in `verdict` when no verdict came (besides `nieocenione`). */
    public const REASON_TIMEOUT = 'timeout';

    /**
     * Recorded in `verdict` when the gateway refused the post (a limit, an overload) until
     * after its receive timeout (shared rule F5c): the failure mode at once.
     */
    public const REASON_GATEWAY_LIMIT = 'gateway_limit';
    public const REASON_CONFIG_ERROR = 'config_error';

    /**
     * Recorded in `verdict` when the plugin is switched on but its settings cannot submit
     * anything (no key or secret, an unusable gateway address, an unknown profile).
     */
    public const REASON_NOT_CONFIGURED = 'not_configured';
    public const REASON_NO_TEXT = 'no_text';

    /**
     * Recorded in `verdict` when the post's text could not be read (a PCRE failure in
     * {@see Text}): not an empty text, so nothing was sent and the failure mode decides.
     */
    public const REASON_TEXT_ERROR = 'text_error';

    /**
     * In `verdict` of a row an earlier version left to the moderator who edited the post before
     * its verdict came; such an edit starts a new revision now. Kept for the rows still listed.
     */
    public const REASON_EDITED = 'edited';

    /**
     * The failure-mode reasons after which an edit sends the post again, as a new
     * revision: no verdict was ever given for its text ({@see Platform::revise}) — including
     * a post that had no text to assess, which a later body or poll may give it.
     */
    public const REVISED_REASONS = [self::REASON_TIMEOUT, self::REASON_CONFIG_ERROR, self::REASON_TEXT_ERROR,
        self::REASON_NO_TEXT];

    /**
     * Recorded in `verdict` when a verdict came for a post whose text is not the one that
     * was sent (changed past the edit hook, or no digest was kept): a human decides.
     */
    public const REASON_TEXT_CHANGED = 'text_changed';

    /**
     * Recorded in `verdict` when a publishing verdict came for a post longer than what was
     * sent: it judged the beginning only, so the failure mode decides.
     */
    public const REASON_TRUNCATED = 'truncated';

    /**
     * Recorded in `verdict` when applying a verdict or the failure mode threw
     * {@see Applier::MAX_FAILURES} times for the post: nothing more is done to it, and a
     * human decides.
     */
    public const REASON_APPLY_ERROR = 'apply_error';
}
