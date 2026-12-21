<?php

namespace Flarum\Gdpr\Tests\integration\forum;

use Carbon\Carbon;
use Flarum\Forum\Auth\Registration;
use Flarum\Forum\Auth\ResponseFactory;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\Http\AccessToken;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Psr\Http\Message\ResponseInterface;

class LoginErasureTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-21 09:00:00');
        $this->extension('flarum-gdpr');
        $this->prepareDatabase([
            'users' => [$this->normalUser()],
            'gdpr_erasure' => [[
                'id' => 1, 'user_id' => 2, 'status' => 'cooling_off',
                'created_at' => Carbon::now()->subHours(168)->addSecond(),
            ]],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function login(string $password): ResponseInterface
    {
        return $this->send($this->request('POST', '/login', [
            'json' => ['identification' => 'normal', 'password' => $password],
        ])->withAttribute('bypassCsrfToken', true));
    }

    private function assertCancelledWithNotice(ResponseInterface $login): void
    {
        $this->assertSame(200, $login->getStatusCode());
        $request = ErasureRequest::findOrFail(1);
        $this->assertSame('cancelled', $request->status);
        $this->assertTrue($request->cancelled_at->equalTo(Carbon::now()));
        $page = $this->send($this->request('GET', '/', ['cookiesFrom' => $login]));
        $this->assertSame(200, $page->getStatusCode());
        $this->assertStringContainsString('"gdprErasureCancelled":true', (string) $page->getBody());
        $next = $this->send($this->request('GET', '/', ['cookiesFrom' => $page]));
        $this->assertStringNotContainsString('"gdprErasureCancelled":true', (string) $next->getBody());
    }

    public function test_only_successful_password_login_cancels_before_deadline(): void
    {
        $this->assertSame(401, $this->login('incorrect')->getStatusCode());
        $this->assertSame('cooling_off', ErasureRequest::findOrFail(1)->status);
        $this->assertCancelledWithNotice($this->login('too-obscure'));
    }

    public function test_oauth_login_cancels_but_registration_response_does_not(): void
    {
        $this->database()->table('login_providers')->insert([
            'user_id' => 2, 'provider' => 'passport', 'identifier' => 'existing-subject',
        ]);
        $factory = $this->app()->getContainer()->make(ResponseFactory::class);
        $registration = $factory->make('passport', 'new-subject', function (Registration $registration) {
            $registration->provideTrustedEmail('new@machine.local')->setPayload(['id' => 'new-subject']);
        });
        $this->assertStringContainsString('"token"', (string) $registration->getBody());
        $this->assertSame('cooling_off', ErasureRequest::findOrFail(1)->status);
        $this->assertCancelledWithNotice($factory->make('passport', 'existing-subject', function () {
            $this->fail('An existing binding should not start registration.');
        }));
    }

    public function test_restore_touch_and_background_requests_do_not_cancel(): void
    {
        $cookie = $this->request('GET', '/api', ['authenticatedAs' => 2]);
        $first = $this->send($cookie);
        $this->assertSame(200, $first->getStatusCode());
        $session = $this->send($this->request('GET', '/api', ['cookiesFrom' => $first]));
        $this->assertSame(200, $session->getStatusCode());
        $token = AccessToken::findValid($cookie->getAttribute('tests_token'));
        $token->last_activity_at = Carbon::now()->subMinutes(5);
        $token->save();
        $api = $this->send($this->request('GET', '/api')->withHeader('Authorization', 'Token '.$token->token));
        $this->assertSame(200, $api->getStatusCode());
        $this->assertTrue($token->fresh()->last_activity_at->equalTo(Carbon::now()));
        $this->assertSame('cooling_off', ErasureRequest::findOrFail(1)->status);
        $this->assertNull(ErasureRequest::findOrFail(1)->cancelled_at);
    }

    public function test_login_at_exact_deadline_does_not_cancel(): void
    {
        Carbon::setTestNow(Carbon::now()->addSecond());
        $this->assertSame(200, $this->login('too-obscure')->getStatusCode());
        $this->assertSame('cooling_off', ErasureRequest::findOrFail(1)->status);
    }
}
