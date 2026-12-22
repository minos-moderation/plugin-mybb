<?php

/*
 * Minos — moderacja postów: the MyBB 1.8 plugin's entry file.
 *
 * MyBB includes this file for an activated plugin (and on the plugin list, for `_info`).
 * It only wires MyBB's hooks and lifecycle functions to the classes in
 * `inc/plugins/minos/src/` (namespace `Minos\MyBB`); `Platform` is the one class that talks
 * to MyBB. Every hook function returns nothing: MyBB's `run_hooks` replaces a hook's
 * arguments with any truthy return value.
 *
 * Licence: GPL-2.0 (see LICENSE). The bundled `minos-moderation/client-php` is MIT.
 */

if (!defined('IN_MYBB')) {
    die('This file cannot be accessed directly.');
}

require_once __DIR__ . '/minos/autoload.php';

// A new post: held in the validate hooks, sent once it has its pid.
$plugins->add_hook('datahandler_post_validate_post', 'minos_hook_validate_post');
$plugins->add_hook('datahandler_post_validate_thread', 'minos_hook_validate_thread');
$plugins->add_hook('datahandler_post_insert_post_end', 'minos_hook_inserted_post');
$plugins->add_hook('datahandler_post_insert_thread_end', 'minos_hook_inserted_thread');
// An edit of a post still waiting for its verdict.
$plugins->add_hook('datahandler_post_update', 'minos_hook_updated');
// A poll created or changed: part of its thread's first post (`polls.php`).
$plugins->add_hook('polls_do_newpoll_end', 'minos_hook_poll_changed');
$plugins->add_hook('polls_do_editpoll_end', 'minos_hook_poll_changed');
// The form shown again after a failed validation: the post was not inserted.
$plugins->add_hook('newreply_start', 'minos_hook_form_shown');
$plugins->add_hook('newthread_start', 'minos_hook_form_shown');
// The ModCP's moderation queue: the gateway's verdict at each post the plugin holds.
$plugins->add_hook('modcp_modqueue_posts_end', 'minos_hook_modqueue_posts');
$plugins->add_hook('modcp_modqueue_threads_end', 'minos_hook_modqueue_threads');
// A moderator's decision about a post, wherever it is made: a report of a wrong verdict.
$plugins->add_hook('class_moderation_approve_posts', 'minos_hook_posts_shown');
$plugins->add_hook('class_moderation_restore_posts', 'minos_hook_posts_shown');
$plugins->add_hook('class_moderation_approve_threads', 'minos_hook_threads_shown');
$plugins->add_hook('class_moderation_restore_threads', 'minos_hook_threads_shown');
$plugins->add_hook('class_moderation_unapprove_posts', 'minos_hook_posts_hidden');
$plugins->add_hook('class_moderation_soft_delete_posts', 'minos_hook_posts_hidden');
$plugins->add_hook('class_moderation_unapprove_threads', 'minos_hook_threads_hidden');
$plugins->add_hook('class_moderation_soft_delete_threads', 'minos_hook_threads_hidden');
$plugins->add_hook('class_moderation_delete_post_start', 'minos_hook_post_deletion');
$plugins->add_hook('class_moderation_delete_thread_start', 'minos_hook_thread_deletion');
$plugins->add_hook('datahandler_user_delete_posts', 'minos_hook_user_purged');
// The ModCP's report list: the "last report" cell of the plugin's own reports (uid 0).
$plugins->add_hook('modcp_reports_report', 'minos_hook_modcp_report');

if (defined('IN_ADMINCP')) {
    $plugins->add_hook('admin_config_settings_change', 'minos_hook_settings_change');
    $plugins->add_hook('admin_formcontainer_output_row', 'minos_hook_form_row');
    $plugins->add_hook('admin_tools_action_handler', 'minos_hook_tools_actions');
    $plugins->add_hook('admin_tools_menu_logs', 'minos_hook_tools_menu_logs');
    $plugins->add_hook('admin_tools_permissions', 'minos_hook_tools_permissions');
    $plugins->add_hook('admin_load', 'minos_hook_admin_load');
}

/**
 * MyBB's plugin information.
 *
 * @return array<string,string> Name, description (with the webhook address), version…
 */
function minos_info()
{
    return \Minos\MyBB\Plugin::instance()->installer->info();
}

/**
 * Creates the tables, the settings group and the task.
 */
function minos_install()
{
    \Minos\MyBB\Plugin::instance()->installer->install();
}

/**
 * Whether the settings group exists.
 *
 * @return bool True when installed.
 */
function minos_is_installed()
{
    return \Minos\MyBB\Plugin::instance()->installer->isInstalled();
}

/**
 * Withdraws the consent to human review, then removes the settings and the task; asks whether
 * to drop the tables.
 */
function minos_uninstall()
{
    \Minos\MyBB\Plugin::instance()->installer->uninstall();
}

/**
 * Refreshes the settings' texts and switches the task on.
 */
function minos_activate()
{
    \Minos\MyBB\Plugin::instance()->installer->activate();
}

/**
 * Switches the task off. Posts already held stay in MyBB's moderation queue; the first task
 * run after a later activation sends again what was waiting.
 */
function minos_deactivate()
{
    \Minos\MyBB\Plugin::instance()->installer->deactivate(TIME_NOW);
}

/**
 * `datahandler_post_validate_post`.
 *
 * @param object $handler The `PostDataHandler`.
 */
function minos_hook_validate_post($handler)
{
    \Minos\MyBB\Plugin::instance()->submitter->onValidate($handler, false);
}

/**
 * `datahandler_post_validate_thread`.
 *
 * @param object $handler The `PostDataHandler`.
 */
function minos_hook_validate_thread($handler)
{
    \Minos\MyBB\Plugin::instance()->submitter->onValidate($handler, true);
}

/**
 * `datahandler_post_insert_post_end`.
 *
 * @param object $handler The `PostDataHandler`.
 */
function minos_hook_inserted_post($handler)
{
    \Minos\MyBB\Plugin::instance()->submitter->onInserted($handler, false, TIME_NOW);
}

/**
 * `datahandler_post_insert_thread_end`.
 *
 * @param object $handler The `PostDataHandler`.
 */
function minos_hook_inserted_thread($handler)
{
    \Minos\MyBB\Plugin::instance()->submitter->onInserted($handler, true, TIME_NOW);
}

/**
 * `datahandler_post_update`.
 *
 * @param object $handler The `PostDataHandler`.
 */
function minos_hook_updated($handler)
{
    \Minos\MyBB\Plugin::instance()->submitter->onUpdated($handler, TIME_NOW);
}

/**
 * `polls_do_newpoll_end`, `polls_do_editpoll_end` (no arguments: `polls.php` keeps the
 * thread in its global `$thread`).
 */
function minos_hook_poll_changed()
{
    \Minos\MyBB\Plugin::instance()->submitter->onPollChanged(TIME_NOW);
}

/**
 * `newreply_start`, `newthread_start`.
 */
function minos_hook_form_shown()
{
    \Minos\MyBB\Plugin::instance()->submitter->onFormShown();
}

/**
 * `modcp_modqueue_posts_end` (no arguments: `modcp.php` keeps the list in its global `$posts`).
 */
function minos_hook_modqueue_posts()
{
    \Minos\MyBB\Plugin::instance()->modQueue->onRendered(false);
}

/**
 * `modcp_modqueue_threads_end` (the list in the global `$threads`).
 */
function minos_hook_modqueue_threads()
{
    \Minos\MyBB\Plugin::instance()->modQueue->onRendered(true);
}

/**
 * `modcp_reports_report` (no arguments: the report in `modcp.php`'s globals `$report`,
 * `$report_data`).
 */
function minos_hook_modcp_report()
{
    \Minos\MyBB\Plugin::instance()->modQueue->onReportRendered();
}

/**
 * `class_moderation_approve_posts`, `class_moderation_restore_posts`.
 *
 * @param array<int,int|string> $pids The posts.
 */
function minos_hook_posts_shown($pids)
{
    \Minos\MyBB\Plugin::instance()->decisions->onPosts($pids, \Minos\MyBB\Decisions::SAFE, TIME_NOW);
}

/**
 * `class_moderation_approve_threads`, `class_moderation_restore_threads`.
 *
 * @param array<int,int|string> $tids The threads.
 */
function minos_hook_threads_shown($tids)
{
    \Minos\MyBB\Plugin::instance()->decisions->onThreads($tids, \Minos\MyBB\Decisions::SAFE, TIME_NOW);
}

/**
 * `class_moderation_unapprove_posts`, `class_moderation_soft_delete_posts`.
 *
 * @param array<int,int|string> $pids The posts.
 */
function minos_hook_posts_hidden($pids)
{
    \Minos\MyBB\Plugin::instance()->decisions->onPosts($pids, \Minos\MyBB\Decisions::BLOCKED, TIME_NOW);
}

/**
 * `class_moderation_unapprove_threads`, `class_moderation_soft_delete_threads`.
 *
 * @param array<int,int|string> $tids The threads.
 */
function minos_hook_threads_hidden($tids)
{
    \Minos\MyBB\Plugin::instance()->decisions->onThreads($tids, \Minos\MyBB\Decisions::BLOCKED, TIME_NOW);
}

/**
 * `class_moderation_delete_post_start`.
 *
 * @param int|string $pid The post.
 */
function minos_hook_post_deletion($pid)
{
    \Minos\MyBB\Plugin::instance()->decisions->onPostDeletion($pid, TIME_NOW);
}

/**
 * `class_moderation_delete_thread_start`.
 *
 * @param int|string $tid The thread.
 */
function minos_hook_thread_deletion($tid)
{
    \Minos\MyBB\Plugin::instance()->decisions->onThreadDeletion($tid, TIME_NOW);
}

/**
 * `datahandler_user_delete_posts`.
 *
 * @param object $handler The `UserDataHandler`.
 */
function minos_hook_user_purged($handler)
{
    \Minos\MyBB\Plugin::instance()->decisions->onUserPurged($handler);
}

/**
 * `admin_config_settings_change`.
 */
function minos_hook_settings_change()
{
    \Minos\MyBB\Plugin::instance()->admin->onSettingsChange();
}

/**
 * `admin_formcontainer_output_row`.
 *
 * @param array<string,mixed> $args The row's parts, by reference.
 */
function minos_hook_form_row(&$args)
{
    \Minos\MyBB\Plugin::instance()->admin->onFormRow($args);
}

/**
 * `admin_tools_action_handler`.
 *
 * @param array<string,array<string,string>> $actions The module's actions.
 */
function minos_hook_tools_actions(&$actions)
{
    \Minos\MyBB\Plugin::instance()->admin->onToolsActions($actions);
}

/**
 * `admin_tools_menu_logs`.
 *
 * @param array<int|string,array<string,string>> $menu The Logs sidebar.
 */
function minos_hook_tools_menu_logs(&$menu)
{
    \Minos\MyBB\Plugin::instance()->admin->onToolsMenuLogs($menu);
}

/**
 * `admin_tools_permissions`.
 *
 * @param array<string,string> $permissions The module's permissions.
 */
function minos_hook_tools_permissions(&$permissions)
{
    \Minos\MyBB\Plugin::instance()->admin->onToolsPermissions($permissions);
}

/**
 * `admin_load`.
 */
function minos_hook_admin_load()
{
    \Minos\MyBB\Plugin::instance()->admin->onLoad();
}
