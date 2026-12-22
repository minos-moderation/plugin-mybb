<?php

declare(strict_types=1);

namespace Minos\MyBB\Tests\EndToEnd;

use Minos\Mock\Config;
use Minos\MyBB\Plugin;
use Minos\MyBB\Status;
use Minos\MyBB\Tests\Support\Forum;
use PHPUnit\Framework\TestCase;

/**
 * The plugin against the mock gateway of `minos-moderation/client-php`, over HTTP:
 *
 * - `bin/build-zip.sh --stage-only` stages the distributable (the build itself is tested);
 * - PHP's built-in server serves the STAGED forum root — the real `minos-webhook.php`, with
 *   a fake `inc/init.php` over the SQLite file this test shares;
 * - another serves the mock gateway, told to deliver to that webhook;
 * - `forum-cli.php`, run from the staged root, installs the plugin and writes the posts
 *   through its hooks, sent with cURL — both sides run the staged plugin, not this
 *   repository's classes — and the mock's worker CLI delivers the verdicts, signed like the
 *   gateway signs.
 *
 * The mock chooses verdicts from `[minos:…]` markers in the text (its README).
 */
final class EndToEndTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    private const MOCK = self::ROOT . '/vendor/minos-moderation/client-php/mock-gateway';

    /** @var array<int,array{0:resource,1:int}> Started servers and their ports. */
    private $servers = [];

    /** @var string */
    private $dir;

    protected function setUp(): void
    {
        // The mock's own loader: Composer knows only the library of the client package.
        require_once self::MOCK . '/autoload.php';
        $this->dir = sys_get_temp_dir() . '/minos-mybb-e2e-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/mock', 0700, true);
    }

    protected function tearDown(): void
    {
        foreach ($this->servers as [$server, $port]) {
            proc_terminate($server);
            proc_close($server);
            // A server that outlives its test is a leak.
            $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            self::assertFalse($socket, "the server on port {$port} is still running");
        }
        self::remove($this->dir);
        Plugin::reset();
    }

    public function testVerdictsFromTheMockGatewayAreAppliedThroughTheWebhook(): void
    {
        // The distributable, staged by the real build script from this repository's vendor/.
        $this->runCommand([self::ROOT . '/bin/build-zip.sh', '--stage-only'],
            ['MINOS_VENDOR_DIR' => self::ROOT . '/vendor', 'MINOS_BUILD_DIR' => $this->dir . '/build']);
        $forumRoot = $this->dir . '/build/stage/Upload';
        self::assertFileExists($forumRoot . '/inc/plugins/minos/vendor/minos-moderation/client-php/src/Signature.php');
        self::assertDirectoryDoesNotExist($forumRoot . '/inc/plugins/minos/vendor/minos-moderation/client-php/mock-gateway');
        copy(__DIR__ . '/fixtures/init.php', $forumRoot . '/inc/init.php');
        copy(__DIR__ . '/fixtures/forum-cli.php', $forumRoot . '/forum-cli.php');

        $database = $this->dir . '/forum.sqlite';
        Forum::create($database); // the schema, in this process; the forum itself runs staged
        [$receiverPort, $forumEnv] = $this->serveForum($forumRoot, $database);
        $mockEnv = [
            'MINOS_MOCK_WEBHOOK_URL' => "http://127.0.0.1:{$receiverPort}/minos-webhook.php",
            'MINOS_MOCK_DATA_DIR'    => $this->dir . '/mock',
            'MINOS_MOCK_DELAY_S'     => '0',
        ];
        $mockPort = $this->serve(self::MOCK . '/public', $mockEnv);

        // Install and post from the STAGED tree, as a forum would.
        $posted = json_decode($this->runCommand([PHP_BINARY, $forumRoot . '/forum-cli.php'], $forumEnv, (string)json_encode([
            'install' => [
                'minos_enabled'        => '1',
                'minos_gateway_url'    => "http://127.0.0.1:{$mockPort}",
                'minos_api_key'        => Config::DEFAULT_KEY,
                'minos_webhook_secret' => Config::DEFAULT_SECRET,
            ],
            'user'  => ['uid' => 7, 'postnum' => 1, 'moderateposts' => 0],
            'posts' => [
                'safe'     => [false, 'Świetny wpis!'],
                'blocked'  => [false, 'spadaj [minos:blokuj] [minos:kategoria=nekanie]'],
                'censored' => [false, 'to jest [minos:cenzuruj] [[głupi]] pomysł'],
                'none'     => [false, 'coś [minos:nieocenione]'],
                'support'  => [false, 'Jest mi bardzo źle [minos:kategoria=samookaleczenie]'],
                'twice'    => [false, 'Dwa razy [minos:dwa-razy]'],
                'forged'   => [false, 'Podrobiony [minos:zly-podpis]'],
                'thread'   => [true, 'Pierwszy post wątku.', 'Wątek z bramy'],
                'edited'   => [false, 'Pierwsza wersja [minos:blokuj]'],
                // A7 after a person's decision, each delivered twice: an author's edit
                // replaces the first; a moderator approves the second after its timeout.
                'replaced' => [false, 'Pierwsza prośba [minos:blokuj] [minos:wsparcie] [minos:dwa-razy]'],
                'approved' => [false, 'Zatwierdzony [minos:blokuj] [minos:wsparcie] [minos:dwa-razy]'],
                // Its verdict comes while the task holds the row for its timeout.
                'inflight' => [false, 'W trakcie [minos:blokuj] [minos:wsparcie]'],
            ],
        ])), true);
        self::assertStringStartsWith(realpath($forumRoot), (string)$posted['plugin'], 'the posting side ran the staged plugin');
        $pids = array_map('intval', (array)$posted['pids']);
        self::assertCount(12, $pids);

        $forum = Forum::create($database);
        foreach ($pids as $name => $pid) {
            self::assertSame(Status::PENDING, $forum->row($pid)['status'], "{$name}: the mock accepted it (202)");
            self::assertSame(0, (int)$forum->post($pid)['visible'], "{$name}: held until its verdict");
        }

        // Its author edits a post while it waits; the task sends the edit as revision 1. The
        // mock then delivers both verdicts, the stale one about the first text first. The
        // same run holds `approved` for its timeout (accepted 21 minutes ago), and a
        // moderator then approves it, as the ModCP queue does.
        $forum->platform()->updatePending($pids['approved'], ['accepted_at' => time() - 21 * 60]);
        $this->runCommand([PHP_BINARY, $forumRoot . '/forum-cli.php'], $forumEnv, (string)json_encode([
            'user'  => ['uid' => 7, 'postnum' => 1, 'moderateposts' => 0],
            'edits' => [$pids['edited'] => 'Poprawiona wersja.', $pids['replaced'] => 'Poprawiona prośba.'],
            'task'  => true,
        ]));
        self::assertSame([Status::HELD, Status::REASON_TIMEOUT],
            [$forum->row($pids['approved'])['status'], $forum->row($pids['approved'])['verdict']], 'held for its timeout');
        $forum->db->update_query('posts', ['visible' => 1], "pid='" . $pids['approved'] . "'");
        self::assertSame([Status::PENDING, '1'], [$forum->row($pids['edited'])['status'], (string)$forum->row($pids['edited'])['rev']],
            'revision 1 accepted (202)');
        // The task claims `inflight` to time it out, as its run does first, when the mock
        // delivers its verdict.
        self::assertTrue($forum->platform()->claimPending($pids['inflight'], time()));

        // Two passes: `[minos:dwa-razy]` is delivered again on the second.
        $first = $this->runCommand([PHP_BINARY, self::MOCK . '/bin/worker.php', '--once'], $mockEnv);
        $second = $this->runCommand([PHP_BINARY, self::MOCK . '/bin/worker.php', '--once'], $mockEnv);
        self::assertStringContainsString('mybb:' . $pids['forged'] . ' ponowienie 401', $first, 'a forged delivery is refused');
        self::assertMatchesRegularExpression('/mybb:' . $pids['twice'] . ' dostarczony 200/', $second, 'the repeat reached the webhook');
        // While the task holds `inflight`, its verdict is not acknowledged. The task's step
        // then holds it (fail-closed, `timeout`), and the redelivery — after the mock's
        // backoff — is applied as on time, with its signal.
        self::assertStringContainsString('mybb:' . $pids['inflight'] . ' ponowienie 503', $first, 'not acknowledged while claimed');
        self::assertNotContains($pids['inflight'], array_map('intval', array_column($forum->reports(), 'id')), 'nothing raised while claimed');
        $forum->platform()->updatePending($pids['inflight'],
            ['status' => Status::HELD, 'verdict' => Status::REASON_TIMEOUT, 'decided_at' => time()]);
        $redelivered = $second;
        for ($pass = 0; $pass < 40 && !preg_match('/mybb:' . $pids['inflight'] . ' dostarczony 200/', $redelivered); $pass++) {
            usleep(150000);
            $redelivered .= $this->runCommand([PHP_BINARY, self::MOCK . '/bin/worker.php', '--once'], $mockEnv);
        }
        self::assertMatchesRegularExpression('/mybb:' . $pids['inflight'] . ' dostarczony 200/', $redelivered, 'delivered again');

        $state = function (string $name) use ($forum, $pids): array {
            $row = $forum->row($pids[$name]);
            return [(int)$forum->post($pids[$name])['visible'], $row['status'], $row['verdict']];
        };
        self::assertSame([1, Status::PUBLISHED, 'bezpieczne'], $state('safe'));
        self::assertSame([0, Status::HELD, 'zablokowane'], $state('blocked'));
        self::assertSame('nekanie', $forum->row($pids['blocked'])['categories']);
        self::assertSame([0, Status::HELD, 'nieocenione'], $state('none'), 'fail-closed by default');
        self::assertSame([1, Status::PUBLISHED, 'bezpieczne'], $state('support'));
        self::assertSame('1', (string)$forum->row($pids['support'])['support']);
        self::assertSame([1, Status::PUBLISHED, 'bezpieczne'], $state('twice'));
        self::assertSame([0, Status::PENDING, ''], $state('forged'));
        self::assertSame([1, Status::PUBLISHED, 'bezpieczne'], $state('thread'));
        self::assertMatchesRegularExpression('/mybb:' . $pids['edited'] . '\.1 dostarczony 200/', $first, 'revision 1 was delivered');
        self::assertSame([1, Status::PUBLISHED, 'bezpieczne'], $state('edited'), 'the stale verdict was not applied');
        // The mock masks one character per character, as the contract does.
        self::assertSame([1, Status::CENSORED, 'ocenzurowane'], $state('censored'));
        self::assertSame('to jest [minos:cenzuruj] [[█████]] pomysł', $forum->post($pids['censored'])['message']);
        self::assertSame('to jest [minos:cenzuruj] [[głupi]] pomysł', $forum->row($pids['censored'])['original_text']);

        // A7: the verdicts a person's decision overtook are not applied, but their
        // `wsparcie` reaches the moderators once, with the note — the repeats raise nothing.
        foreach (['replaced', 'approved'] as $name) {
            self::assertMatchesRegularExpression('/mybb:' . $pids[$name] . ' dostarczony 200/', $second, "{$name}: delivered again");
        }
        self::assertSame([1, Status::PUBLISHED, 'bezpieczne'], $state('replaced'), 'as the verdict on its new text left it');
        self::assertSame([1, Status::HELD, Status::REASON_TIMEOUT], $state('approved'), 'as the moderator left it');
        self::assertSame([0, Status::HELD, 'zablokowane'], $state('inflight'), 'the redelivery applied the verdict');
        $reports = [];
        foreach ($forum->reports() as $report) {
            $reports[(int)$report['id']][] = $report['reason'];
        }
        $note = $forum->platform()->lang('minos_support_report_after_decision', 'zablokowane');
        self::assertSame([$pids['support'], $pids['replaced'], $pids['approved'], $pids['inflight']], array_keys($reports));
        self::assertSame([[$note], [$note]], [$reports[$pids['replaced']], $reports[$pids['approved']]]);
        self::assertSame([$forum->platform()->lang('minos_support_report', 'zablokowane')], $reports[$pids['inflight']]);
    }

    /**
     * Shared rule F5a over HTTP, with the real cURL transport of the staged plugin: at the
     * gateway's address something else answers (`foreign-router.php`) — a `200`, a `201`
     * and a `204`, each naming the post in a body like the gateway's acceptance, then a
     * `408`. None is an acceptance or a configuration error: the post stays held and
     * waits, retried after a backoff that doubles, and the sending pauses; the ACP is told
     * that something else answers there. Once the address is the mock gateway's, its `202`
     * accepts the post and its verdict is applied through the webhook.
     */
    public function testOnlyTheGatewaysAcceptanceAcceptsAPostOverHttp(): void
    {
        [$forumRoot, $forumEnv, $mockEnv, $mockPort] = $this->stage();
        $count = $this->dir . '/foreign.count';
        $foreignPort = $this->serveRouter(__DIR__ . '/fixtures/foreign-router.php',
            ['MINOS_E2E_STATUSES' => '200,201,204,408', 'MINOS_E2E_COUNT' => $count]);
        $job = function (array $job) use ($forumRoot, $forumEnv): array {
            return (array)json_decode($this->runCommand([PHP_BINARY, $forumRoot . '/forum-cli.php'], $forumEnv,
                (string)json_encode($job + ['user' => ['uid' => 7, 'postnum' => 1, 'moderateposts' => 0]])), true);
        };
        $posted = $job([
            'install' => [
                'minos_enabled'        => '1',
                'minos_gateway_url'    => "http://127.0.0.1:{$foreignPort}",
                'minos_api_key'        => Config::DEFAULT_KEY,
                'minos_webhook_secret' => Config::DEFAULT_SECRET,
            ],
            'posts' => ['post' => [false, 'Wpis wysłany pod adres, pod którym nie ma bramy.']],
        ]);
        $pid = (int)$posted['pids']['post'];
        $t0 = (int)$posted['now'];
        $forum = Forum::create($this->dir . '/forum.sqlite');
        $seen = function () use ($forum, $pid): array {
            $row = $forum->row($pid);
            return [$row['status'], $row['error_code'], (int)$row['attempts'], (int)$forum->post($pid)['visible']];
        };
        self::assertSame([Status::RETRY, 'http_200', 1, 0], $seen(), 'a 200 naming the post is no acceptance');
        self::assertSame('http_200', $posted['state']['pause']['kod'], 'and pauses the sending');
        self::assertSame('http_200', $posted['state']['foreign_answer']['kod'], 'for the ACP notice');
        self::assertNull($forum->platform()->lastLog(['config_error']), 'nor a configuration error');

        // The task sends it again after each backoff: 60 s, 120 s, 240 s.
        $at = $t0 + 61;
        $job(['task_at' => $at]);
        self::assertSame([Status::RETRY, 'http_201', 2, 0], $seen(), 'a 201 neither');
        $at += 121;
        $job(['task_at' => $at]);
        self::assertSame([Status::RETRY, 'http_204', 3, 0], $seen(), 'a 204 neither');
        $at += 241;
        $ran = $job(['task_at' => $at]);
        self::assertSame([Status::RETRY, 'http_408', 4, 0], $seen(), 'a 408 is a network failure: retried');
        self::assertSame('http_408', $ran['state']['pause']['kod']);
        self::assertSame('4', (string)file_get_contents($count), 'four requests reached the foreign address');

        // The administrator corrects the address: the mock's 202 accepts it, its verdict applies.
        $at += 481;
        $accepted = $job(['set' => ['minos_gateway_url' => "http://127.0.0.1:{$mockPort}"], 'task_at' => $at]);
        self::assertSame([Status::PENDING, '', 5, 0], $seen(), 'the gateway\'s 202 accepts it');
        self::assertNull($accepted['state']['foreign_answer'], 'and clears the notice');
        $delivered = $this->runCommand([PHP_BINARY, self::MOCK . '/bin/worker.php', '--once'], $mockEnv);
        self::assertMatchesRegularExpression('/mybb:' . $pid . ' dostarczony 200/', $delivered);
        self::assertSame([Status::PUBLISHED, 1], [$forum->row($pid)['status'], (int)$forum->post($pid)['visible']]);
        self::assertSame('4', (string)file_get_contents($count), 'nothing more went to the foreign address');
    }

    /**
     * Shared rule F11 over HTTP, on the mock gateway's three key-store `503`s: the post
     * stays waiting, the sending pauses for the answer's `ponow_za_s`, and the same key,
     * still configured, sends it again — never a configuration error.
     *
     * @dataProvider keyStoreRefusals
     */
    public function testAKeyStore503KeepsTheKeyAndSendsAgainAfterTheWait(string $code, int $waitS): void
    {
        [$forumRoot, $forumEnv, $mockEnv] = $this->stage();
        $force = $this->dir . '/force';
        $keys = $this->dir . '/keys';
        file_put_contents($force, $code);
        $port = $this->serveRouter(__DIR__ . '/fixtures/forced-router.php', $mockEnv + [
            'MINOS_E2E_MOCK' => self::MOCK, 'MINOS_E2E_FORCE' => $force, 'MINOS_E2E_KEYS' => $keys,
        ]);
        $job = function (array $job) use ($forumRoot, $forumEnv): array {
            return (array)json_decode($this->runCommand([PHP_BINARY, $forumRoot . '/forum-cli.php'], $forumEnv,
                (string)json_encode($job + ['user' => ['uid' => 7, 'postnum' => 1, 'moderateposts' => 0]])), true);
        };

        $posted = $job([
            'install' => [
                'minos_enabled'        => '1',
                'minos_gateway_url'    => "http://127.0.0.1:{$port}",
                'minos_api_key'        => Config::DEFAULT_KEY,
                'minos_webhook_secret' => Config::DEFAULT_SECRET,
            ],
            'posts' => ['post' => [false, 'Wpis czeka, aż magazyn kluczy bramy wróci.']],
        ]);
        $pid = (int)$posted['pids']['post'];
        $t0 = (int)$posted['now'];
        $forum = Forum::create($this->dir . '/forum.sqlite');
        $seen = function () use ($forum, $pid): array {
            $row = $forum->row($pid);
            return [$row['status'], $row['error_code'], (int)$forum->post($pid)['visible']];
        };
        self::assertSame([Status::RETRY, $code, 0], $seen(), 'the post stays waiting');
        self::assertSame(['until' => $t0 + $waitS, 'kod' => $code], $posted['state']['pause'],
            'the pause is the answer\'s `ponow_za_s`');
        self::assertNull($forum->platform()->lastLog(['config_error']), 'no configuration error');

        unlink($force); // the gateway's key store is back
        $job(['task_at' => $t0 + $waitS - 1]);
        self::assertCount(1, (array)file($keys), 'nothing is sent before the wait ends');
        $job(['task_at' => $t0 + $waitS + 1]);

        self::assertSame([Config::DEFAULT_KEY . "\n", Config::DEFAULT_KEY . "\n"], file($keys), 'the same key again');
        self::assertSame([Status::PENDING, '', 0], $seen(), 'accepted: the key was never dropped');
        $delivered = $this->runCommand([PHP_BINARY, self::MOCK . '/bin/worker.php', '--once'], $mockEnv);
        self::assertMatchesRegularExpression('/mybb:' . $pid . ' dostarczony 200/', $delivered);
        self::assertSame([Status::PUBLISHED, 1], [$forum->row($pid)['status'], (int)$forum->post($pid)['visible']]);
    }

    /** @return array<string,array{0:string,1:int}> The mock's codes and their `ponow_za_s`. */
    public function keyStoreRefusals(): array
    {
        return [
            'the key is being restored'       => ['klucz_odtwarzany', 300],
            'the key store is not reconciled' => ['magazyn_kluczy_nieuzgodniony', 300],
            'the key store is unavailable'    => ['magazyn_niedostepny', 30],
        ];
    }

    /**
     * Shared rules R1–R6 over HTTP, on the mock's report routes, whose stand-in for the review
     * keeps the texts it was given: a moderator's decision is reported; the text reaches the
     * review only with the consent; every refusal that did not count a report, or confirm a
     * withdrawal, is followed by the same request; and the review is empty once the consent is
     * withdrawn, with the plugin switched off.
     */
    public function testTheTextReachesTheReviewOnlyWithTheConsentAndLeavesItWithTheConsent(): void
    {
        [$job, $pids, $review, $force] = $this->moderatedForum(['bez zgody', 'za zgodą']);
        $forum = Forum::create($this->dir . '/forum.sqlite');
        $statuses = static function () use ($forum): array {
            return array_column(array_reverse($forum->platform()->recentReports(10)), 'status');
        };
        $at = time() + 60;
        $job(['moderate' => [['approve_posts', [$pids[0]]]], 'task_at' => $at]);
        self::assertSame(['sent'], $statuses(), 'the mock counted it');
        self::assertSame([], $review(), 'without the consent no text');

        $job(['set' => ['minos_report_consent' => '1'], 'moderate' => [['approve_posts', [$pids[1]]]]]);
        foreach (['przekazanie_nieudane', 'limit_zgloszen_klucza', 'licznik_niedostepny', 'magazyn_niedostepny'] as $code) {
            file_put_contents($force, $code);
            $job(['task_at' => $at += 86400]);
            self::assertSame($code, $forum->platform()->recentReports(1)[0]['error_code']);
            self::assertSame([['sent', 'queued'], []], [$statuses(), $review()], $code);
        }
        unlink($force);
        $job(['task_at' => $at += 86400]);
        self::assertSame(['mybb:' . $pids[1] => 'Wpis za zgodą [minos:blokuj] [minos:kategoria=spam]'], $review());
        self::assertSame(['sent', 'sent'], $statuses());

        // The consent goes off in the database: the task withdraws it, switched off or not.
        $off = ['set' => ['minos_report_consent' => '0', 'minos_enabled' => '0']];
        foreach (['wycofanie_nieudane', 'wycofanie_niedostepne', 'limit_wycofan_klucza', 'klucz_odtwarzany', 'brak_klucza'] as $code) {
            file_put_contents($force, $code);
            $job($off + ['task_at' => $at += 86400]);
            self::assertSame($code, $forum->platform()->openWithdrawals()[0]['error_code']);
            self::assertCount(1, $review(), $code . ': the consent still stands');
        }
        unlink($force);
        $job(['task_at' => $at += 86400]);
        self::assertSame([[], [], []], [$review(), $forum->platform()->openWithdrawals(), $forum->platform()->relayed()]);
    }

    /** Shared rule R7 over HTTP: the review is empty before the key and the tables go. */
    public function testUninstallingThePluginEmptiesTheReview(): void
    {
        [$job, $pids, $review, , $keys] = $this->moderatedForum(['do odinstalowania']);
        $job(['set' => ['minos_report_consent' => '1'], 'moderate' => [['approve_posts', $pids]], 'task' => true]);
        self::assertCount(1, $review());
        $requests = count((array)file($keys));

        $done = $job(['uninstall' => true]);
        self::assertSame([], $review());
        self::assertCount($requests + 1, (array)file($keys), 'one request');
        self::assertSame('', $done['uninstalled'], 'nothing is left to tell');
        self::assertFalse(Forum::create($this->dir . '/forum.sqlite')->db->table_exists('minos_reports'));
    }

    /**
     * The staged forum behind the forcing router, with replies the mock blocked.
     *
     * @param array<int,string> $posts What tells the replies apart.
     * @return array{0:callable,1:array<int,int>,2:callable,3:string,4:string} The forum's CLI, the
     *     replies, what the mock's stand-in for the review holds (item id → text), the file that
     *     forces a refusal, and the file with each request's key.
     */
    private function moderatedForum(array $posts): array
    {
        [$forumRoot, $forumEnv, $mockEnv] = $this->stage();
        $force = $this->dir . '/force';
        $keys = $this->dir . '/keys';
        $port = $this->serveRouter(__DIR__ . '/fixtures/forced-router.php', $mockEnv + [
            'MINOS_E2E_MOCK' => self::MOCK, 'MINOS_E2E_FORCE' => $force, 'MINOS_E2E_KEYS' => $keys,
        ]);
        $job = function (array $job) use ($forumRoot, $forumEnv): array {
            return (array)json_decode($this->runCommand([PHP_BINARY, $forumRoot . '/forum-cli.php'], $forumEnv,
                (string)json_encode($job)), true);
        };
        $posted = $job([
            'install' => [
                'minos_enabled'        => '1',
                'minos_gateway_url'    => "http://127.0.0.1:{$port}",
                'minos_api_key'        => Config::DEFAULT_KEY,
                'minos_webhook_secret' => Config::DEFAULT_SECRET,
            ],
            'user'  => ['uid' => 7, 'postnum' => 1, 'moderateposts' => 0],
            'posts' => array_map(static function (string $post): array {
                return [false, "Wpis {$post} [minos:blokuj] [minos:kategoria=spam]"];
            }, $posts),
        ]);
        $this->runCommand([PHP_BINARY, self::MOCK . '/bin/worker.php', '--once'], $mockEnv);
        $pids = array_map('intval', array_values((array)$posted['pids']));
        $forum = Forum::create($this->dir . '/forum.sqlite');
        foreach ($pids as $pid) {
            self::assertSame('zablokowane', $forum->row($pid)['verdict']);
        }
        $review = function (): array {
            $file = $this->dir . '/mock/relayed.json';
            return is_file($file) ? (array)json_decode((string)file_get_contents($file), true) : [];
        };
        return [$job, $pids, $review, $force, $keys];
    }

    /**
     * Shared rule F10 at the entry: whatever throws before the receiver answers — here
     * MyBB's start (`inc/init.php`), as a database failure does on PHP 8.1+ with mysqli —
     * answers `500` from the real `minos-webhook.php`, which the gateway delivers again.
     * PHP's own page for an uncaught exception is a `200` with `display_errors` on, which
     * the server here has, and would show the error; the answer shows nothing.
     */
    public function testAFailureWhileMyBBStartsAnswers500(): void
    {
        [$forumRoot, $forumEnv] = $this->stage();
        $body = '{"id":"mybb:1","status":"ocenione","kwalifikacja":"bezpieczne","kategorie":[]}';
        $header = \Minos\Client\Signature::sign(Config::DEFAULT_SECRET, $body, time());
        $healthy = $this->post((int)parse_url($forumEnv['MINOS_TEST_BBURL'], PHP_URL_PORT), $body, $header);
        self::assertSame(404, $healthy[0], 'the guard: the same entry answers when MyBB starts (not installed: 404)');

        $failingPort = $this->serve($forumRoot, ['MINOS_TEST_INIT_THROWS' => '1'] + $forumEnv, ['display_errors=1']);
        [$status, $answer] = $this->post($failingPort, $body, $header);

        self::assertSame(500, $status, 'not a 2xx: the gateway delivers again');
        self::assertStringNotContainsString('test-only failure', $answer, 'nothing of the error is shown');
    }

    /**
     * A POST to the staged webhook.
     *
     * @return array{0:int,1:string} The status and the body.
     */
    private function post(int $port, string $body, string $signature): array
    {
        $answer = @file_get_contents("http://127.0.0.1:{$port}/minos-webhook.php", false, stream_context_create(['http' => [
            'method' => 'POST', 'content' => $body, 'ignore_errors' => true, 'timeout' => 10,
            'header' => "Content-Type: application/json\r\nX-Wergiliusz-Podpis: {$signature}\r\n",
        ]]));
        $status = isset($http_response_header[0]) && preg_match('#^HTTP/\S+ ([0-9]{3})#', $http_response_header[0], $m) ? (int)$m[1] : 0;
        return [$status, (string)$answer];
    }

    /**
     * The staged forum served over HTTP next to the mock gateway.
     *
     * @return array{0:string,1:array<string,string>,2:array<string,string>,3:int} The forum
     *     root, its environment, the mock's environment and its port.
     */
    private function stage(): array
    {
        $this->runCommand([self::ROOT . '/bin/build-zip.sh', '--stage-only'],
            ['MINOS_VENDOR_DIR' => self::ROOT . '/vendor', 'MINOS_BUILD_DIR' => $this->dir . '/build']);
        $forumRoot = $this->dir . '/build/stage/Upload';
        copy(__DIR__ . '/fixtures/init.php', $forumRoot . '/inc/init.php');
        copy(__DIR__ . '/fixtures/forum-cli.php', $forumRoot . '/forum-cli.php');
        $database = $this->dir . '/forum.sqlite';
        Forum::create($database);
        [$receiverPort, $forumEnv] = $this->serveForum($forumRoot, $database);
        $mockEnv = [
            'MINOS_MOCK_WEBHOOK_URL' => "http://127.0.0.1:{$receiverPort}/minos-webhook.php",
            'MINOS_MOCK_DATA_DIR'    => $this->dir . '/mock',
            'MINOS_MOCK_DELAY_S'     => '0',
        ];
        return [$forumRoot, $forumEnv, $mockEnv, $this->serve(self::MOCK . '/public', $mockEnv)];
    }

    /**
     * Starts PHP's built-in server with a router script and waits until it answers.
     *
     * @param array<string,string> $env
     * @return int The port.
     */
    private function serveRouter(string $router, array $env): int
    {
        for ($try = 0; $try < 5; $try++) {
            $port = random_int(20000, 40000);
            $server = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", $router],
                [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $env + getenv());
            self::assertIsResource($server);
            for ($wait = 0; $wait < 50; $wait++) {
                $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
                if ($socket !== false) {
                    fclose($socket);
                    $this->servers[] = [$server, $port];
                    return $port;
                }
                usleep(100000);
            }
            proc_terminate($server);
            proc_close($server);
        }
        self::fail('the router did not start');
    }

    /**
     * The staged forum served over HTTP. Its environment names its own address
     * (`MINOS_TEST_BBURL`, the webhook address the mock delivers to), so a port that turns
     * out taken is retried with the environment built again, never served under another
     * port than the one it names.
     *
     * @return array{0:int,1:array<string,string>} The port and the forum's environment.
     */
    private function serveForum(string $forumRoot, string $database): array
    {
        for ($try = 0; $try < 5; $try++) {
            $port = $this->freePort();
            $env = [
                'MINOS_TEST_DB'     => $database,
                'MINOS_TEST_REPO'   => (string)realpath(self::ROOT),
                'MINOS_TEST_BBURL'  => "http://127.0.0.1:{$port}",
            ];
            if ($this->start($forumRoot, $env, $port, [])) {
                return [$port, $env];
            }
        }
        self::fail('the forum\'s built-in server did not start');
    }

    /**
     * A port nothing listens on now.
     */
    private function freePort(): int
    {
        for ($try = 0; $try < 20; $try++) {
            $port = random_int(20000, 40000);
            $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($socket === false) {
                return $port;
            }
            fclose($socket);
        }
        self::fail('no free port');
    }

    /**
     * Starts PHP's built-in server on a free port and waits until it answers.
     *
     * @param array<string,string> $env
     * @param array<int,string>    $ini `php -d` settings for the server.
     * @return int The port.
     */
    private function serve(string $docroot, array $env, array $ini = []): int
    {
        for ($try = 0; $try < 5; $try++) {
            $port = $this->freePort();
            if ($this->start($docroot, $env, $port, $ini)) {
                return $port;
            }
        }
        self::fail('the built-in server did not start');
    }

    /**
     * Starts PHP's built-in server on one port and waits until it answers there.
     *
     * @param array<string,string> $env
     * @param array<int,string>    $ini `php -d` settings for the server.
     * @return bool False when it did not start (the port was taken meanwhile): nothing is
     *     left running.
     */
    private function start(string $docroot, array $env, int $port, array $ini): bool
    {
        $options = [];
        foreach ($ini as $setting) {
            $options[] = '-d';
            $options[] = $setting;
        }
        // An array, not a string: a string runs through `sh -c`, and terminating the
        // shell would leave PHP's server running.
        $server = proc_open(array_merge([PHP_BINARY], $options, ['-S', "127.0.0.1:{$port}", '-t', $docroot]),
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $env + getenv());
        self::assertIsResource($server);
        for ($wait = 0; $wait < 50; $wait++) {
            $status = proc_get_status($server);
            if (!$status['running']) {
                break; // it could not bind: another process took the port meanwhile
            }
            $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($socket !== false) {
                fclose($socket);
                $this->servers[] = [$server, $port];
                return true;
            }
            usleep(100000);
        }
        proc_terminate($server);
        proc_close($server);
        return false;
    }

    /**
     * Runs a command to its end.
     *
     * @param array<int,string>    $command
     * @param array<string,string> $env
     * @param string               $input Its standard input.
     * @return string Its output.
     */
    private function runCommand(array $command, array $env, string $input = ''): string
    {
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env + getenv());
        self::assertIsResource($process);
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $output = (string)stream_get_contents($pipes[1]) . (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), implode(' ', $command) . ":\n" . $output);
        return $output;
    }

    private static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
            return;
        }
        if (is_dir($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    self::remove($path . '/' . $entry);
                }
            }
            rmdir($path);
        }
    }
}
