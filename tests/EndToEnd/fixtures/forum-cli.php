<?php

/*
 * The POSTING side of EndToEndTest, run with PHP's CLI from the staged forum root (copied
 * there next to the fake `inc/init.php`): it boots the forum like a page of MyBB would, so
 * the plugin's entry file, its classes and the client library all load from the STAGED
 * tree, and the real cURL transport talks to the mock gateway.
 *
 * Reads a JSON job on stdin — `install` (settings to store after installing and
 * activating), `set` (settings to store), `user`, `posts` (`[thread, message, subject]`),
 * `edits` (pid → new message, written as MyBB's `update_post` writes it), `moderate`
 * (`[method, ids]` of MyBB's `Moderation`, called by a moderator, uid 9), `uninstall` (as the
 * plugin list calls it once its question is answered), `task` (run the
 * plugin's task once) and `task_at` (run it once as at that Unix time) — and prints the
 * pids, the moment it ran and the plugin's sending state (`pause`, `foreign_answer`) as
 * JSON.
 */

define('IN_MYBB', 1);
define('THIS_SCRIPT', 'forum-cli.php');

require __DIR__ . '/inc/init.php';

$minosJob = (array)json_decode((string)stream_get_contents(STDIN), true);

if (isset($minosJob['install'])) {
    $minosPlugin = \Minos\MyBB\Plugin::instance();
    $minosPlugin->installer->install();
    $minosPlugin->installer->activate();
    $minosForum->set((array)$minosJob['install']);
}
if (isset($minosJob['set'])) {
    $minosForum->set((array)$minosJob['set']);
}
if (isset($minosJob['user'])) {
    $minosForum->mybb->user = (array)$minosJob['user'];
}
$minosPids = [];
foreach ((array)($minosJob['posts'] ?? []) as $name => $minosPost) {
    $minosPids[$name] = (int)$minosForum->write((bool)$minosPost[0], (string)$minosPost[1],
        isset($minosPost[2]) ? ['subject' => (string)$minosPost[2]] : [])->return_values['pid'];
}
foreach ((array)($minosJob['edits'] ?? []) as $minosPid => $minosMessage) {
    $minosForum->edit((int)$minosPid, (string)$minosMessage);
}
foreach ((array)($minosJob['moderate'] ?? []) as $minosCall) {
    $minosForum->mybb->user = ['uid' => 9, 'postnum' => 1, 'moderateposts' => 0];
    $GLOBALS['minos_test']['moderators'] = [9];
    (new Moderation())->{$minosCall[0]}($minosCall[1]);
}
if (!empty($minosJob['uninstall'])) {
    $minosForum->mybb->request_method = 'post';
    $minosForum->mybb->input = ['uninstall' => '1'];
    minos_deactivate();
    minos_uninstall();
}
if (!empty($minosJob['task'])) {
    require_once MYBB_ROOT . 'inc/tasks/minos.php';
    task_minos(['tid' => 1]);
}
if (isset($minosJob['task_at'])) {
    \Minos\MyBB\Plugin::instance()->task->run((int)$minosJob['task_at']);
}
$minosPlatform = \Minos\MyBB\Plugin::instance()->platform;
echo json_encode(['pids' => $minosPids, 'plugin' => (new ReflectionClass(\Minos\MyBB\Plugin::class))->getFileName(),
    'now' => TIME_NOW, 'state' => ['pause' => $minosPlatform->state(\Minos\MyBB\Submitter::PAUSE),
        'foreign_answer' => $minosPlatform->state(\Minos\MyBB\Submitter::FOREIGN)],
    'uninstalled' => (string)($minosForum->lang->success_plugin_uninstalled ?? '')]);
