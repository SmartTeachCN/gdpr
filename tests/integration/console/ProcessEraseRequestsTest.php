<?php

namespace Flarum\Gdpr\Tests\integration\console;

use Carbon\Carbon;
use Flarum\Gdpr\Console\ProcessEraseRequests;
use Flarum\Gdpr\Events\Erased;
use Flarum\Gdpr\Jobs\ErasureJob;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\Http\SessionAccessToken;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\Event\LoggedIn;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher;
use RuntimeException;

class ProcessEraseRequestsTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-21 09:00:00');
        $this->extension('flarum-gdpr');
        $this->setting('mail_driver', 'log');
        $this->setting('flarum-gdpr.default-erasure', 'deletion');
        $this->setting('flarum-gdpr.allow-deletion', true);
        $this->prepareDatabase([
            'users' => [$this->normalUser()],
            'login_providers' => [['user_id' => 2, 'provider' => 'passport', 'identifier' => 'test-binding']],
            'gdpr_erasure' => [[
                'id' => 1, 'user_id' => 2, 'status' => 'cooling_off',
                'reason' => 'Personal information', 'created_at' => Carbon::now()->subHours(168),
            ]],
            'discussions' => [[
                'id' => 10, 'user_id' => 2, 'title' => 'Historical thread', 'slug' => 'thread', 'created_at' => Carbon::now()->subYear(),
            ]],
            'posts' => [[
                'id' => 11, 'discussion_id' => 10, 'user_id' => 2, 'number' => 1, 'type' => 'comment',
                'content' => '<t>Keep this comment</t>', 'ip_address' => '192.0.2.1', 'created_at' => Carbon::now()->subYear(),
            ]],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function runScheduler(): int
    {
        return $this->app()->getContainer()->call([new ProcessEraseRequests(), 'handle']);
    }

    public function test_exact_deadline_anonymizes_once_and_retains_posts(): void
    {
        $events = $this->app()->getContainer()->make(Dispatcher::class);
        $count = 0;
        $events->listen(Erased::class, function () use (&$count) {
            $count++;
        });
        SessionAccessToken::generate(2);
        $deadline = Carbon::now();
        Carbon::setTestNow($deadline->copy()->subSecond());
        $this->assertSame(0, $this->runScheduler());
        $this->assertSame('normal', User::findOrFail(2)->username);
        Carbon::setTestNow($deadline);
        $this->assertSame(0, $this->runScheduler());
        $this->assertSame(0, $this->runScheduler());
        $this->assertSame(1, $count);
        $request = ErasureRequest::findOrFail(1);
        $this->assertSame('processed', $request->status);
        $this->assertSame('anonymization', $request->processed_mode);
        $this->assertTrue($request->processed_at->equalTo($deadline));
        $this->assertNull($request->reason);
        $user = User::findOrFail(2);
        $this->assertTrue($user->anonymized);
        $this->assertSame('Anonymous1', $user->username);
        $this->assertFalse($user->checkPassword('too-obscure'));
        $this->assertFalse($user->loginProviders()->exists());
        $this->assertFalse($user->accessTokens()->exists());
        $post = $this->database()->table('posts')->find(11);
        $this->assertSame('<t>Keep this comment</t>', $post->content);
        $this->assertSame($user->id, $post->user_id);
        $this->assertNull($post->ip_address);
    }

    public function test_failure_after_data_changes_rolls_back_then_retries(): void
    {
        $fail = true;
        $this->app()->getContainer()->make(Dispatcher::class)->listen(Erased::class, function () use (&$fail) {
            if ($fail) {
                $fail = false;
                throw new RuntimeException('Simulated cleanup failure');
            }
        });
        $this->assertSame(1, $this->runScheduler());
        $this->assertSame('normal', User::findOrFail(2)->username);
        $this->assertSame('192.0.2.1', $this->database()->table('posts')->find(11)->ip_address);
        $this->assertTrue(User::findOrFail(2)->loginProviders()->exists());
        $this->assertNull(ErasureRequest::findOrFail(1)->processed_at);
        $this->assertSame(0, $this->runScheduler());
        $this->assertTrue(User::findOrFail(2)->anonymized);
    }

    public function test_login_wins_between_candidate_scan_and_locked_claim(): void
    {
        $events = $this->app()->getContainer()->make(Dispatcher::class);
        $login = new LoggedIn(User::findOrFail(2), SessionAccessToken::generate(2));
        $deadline = Carbon::now();
        $interleaved = false;
        // Simulate a just-before-deadline login committing after the scheduler
        // read its candidate, but before the scheduler can lock and revalidate it.
        ErasureRequest::retrieved(function () use (&$interleaved, $events, $login, $deadline) {
            if (!$interleaved) {
                $interleaved = true;
                Carbon::setTestNow($deadline->copy()->subSecond());
                $events->dispatch($login);
                Carbon::setTestNow($deadline);
            }
        });
        $this->assertSame(0, $this->runScheduler());
        $this->assertTrue($interleaved);
        $this->assertSame('cancelled', ErasureRequest::findOrFail(1)->status);
        $this->assertSame('normal', User::findOrFail(2)->username);
        $this->assertSame(0, $this->runScheduler());
        $this->assertNull(ErasureRequest::findOrFail(1)->processed_at);
    }

    public function test_login_cannot_resurrect_completed_account(): void
    {
        $events = $this->app()->getContainer()->make(Dispatcher::class);
        $login = new LoggedIn(User::findOrFail(2), SessionAccessToken::generate(2));
        $this->assertSame(0, $this->runScheduler());
        $events->dispatch($login);
        $this->assertSame('processed', ErasureRequest::findOrFail(1)->status);
        $this->assertTrue(User::findOrFail(2)->anonymized);
        $this->assertFalse(User::findOrFail(2)->accessTokens()->exists());
    }

    public function test_pending_request_is_private_and_cannot_be_expedited(): void
    {
        $profile = $this->send($this->request('GET', '/api/users/2'));
        $this->assertSame(200, $profile->getStatusCode());
        $this->assertStringNotContainsString('Personal information', (string) $profile->getBody());
        foreach ([['DELETE', '/api/users/2'], ['PATCH', '/api/user-erasure-requests/1']] as [$method, $path]) {
            $response = $this->send($this->request($method, $path, [
                'authenticatedAs' => 1,
                'json' => ['data' => ['attributes' => ['meta' => ['mode' => 'deletion']]]],
            ]));
            $this->assertSame(422, $response->getStatusCode());
        }
        $this->assertSame('cooling_off', ErasureRequest::findOrFail(1)->status);
        $this->assertSame('normal', User::findOrFail(2)->username);
    }

    public function test_cancelled_timestamp_vetoes_stale_pending_status(): void
    {
        $this->database()->table('gdpr_erasure')->where('id', 1)->update(['cancelled_at' => Carbon::now()->subDay()]);
        $this->assertSame(0, $this->runScheduler());
        $this->assertSame('normal', User::findOrFail(2)->username);
    }

    public function test_upgrade_retires_links_and_never_schedules_legacy_requests(): void
    {
        $this->database()->table('gdpr_erasure')->where('id', 1)->update([
            'status' => 'awaiting_user_confirmation', 'verification_token' => 'retired-token',
            'created_at' => Carbon::now()->subYear(),
        ]);
        $this->database()->table('gdpr_erasure')->insert([
            'id' => 2, 'user_id' => 1, 'status' => 'user_confirmed',
            'created_at' => Carbon::now()->subYear(), 'user_confirmed_at' => Carbon::now()->subDays(40),
        ]);
        $migration = require __DIR__.'/../../../migrations/2026_12_21_000000_retire_email_confirmation.php';
        $migration['up']($this->database()->getSchemaBuilder());
        $this->assertSame(404, $this->send($this->request('GET', '/gdpr/erasure/confirm/retired-token'))->getStatusCode());
        $this->assertSame(0, $this->runScheduler());
        $old = ErasureRequest::findOrFail(1);
        $this->assertNull($old->verification_token);
        $this->assertSame('cancelled', $old->status);
        $this->assertNotNull($old->cancelled_at);
        $this->app()->getContainer()->call([new ErasureJob($old), 'handle']);
        $this->assertSame('normal', User::findOrFail(2)->username);
        $this->assertSame('user_confirmed', ErasureRequest::findOrFail(2)->status);
        $this->assertFalse(User::findOrFail(1)->anonymized);
    }
}
