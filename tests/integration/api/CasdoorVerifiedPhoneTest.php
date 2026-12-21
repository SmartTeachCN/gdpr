<?php

namespace Flarum\Gdpr\Tests\integration\api;

use Flarum\Gdpr\CasdoorVerifiedPhoneResolver;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\Http\AccessToken;
use Flarum\Locale\LocaleManager;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ServerRequestInterface;
use SmartTeachCN\AliyunSms\Contracts\SmsSenderInterface;

class CasdoorVerifiedPhoneTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private const SUBJECT = 'subject+one&part=2';
    private const CONFIG = [
        'endpoint'      => 'https://identity.example.invalid/',
        'organization'  => 'test-org',
        'client_id'     => 'mock-application',
        'client_secret' => 'mock-only:not-a-credential',
    ];

    private MockHandler $http;

    protected function setUp(): void
    {
        parent::setUp();
        $this->extension('flarum-gdpr');
        $this->setting('flarum-gdpr.erasure-sms-template', 'mock-notification');
        $this->config('gdpr_casdoor', self::CONFIG);
        $this->prepareDatabase([
            'users' => [$this->normalUser()],
            'login_providers' => [
                ['user_id' => 1, 'provider' => 'passport', 'identifier' => 'another-user'],
                ['user_id' => 2, 'provider' => 'other', 'identifier' => 'another-provider'],
            ],
        ]);
    }

    private function phone(): string
    {
        return '13'.str_repeat('0', 9);
    }

    private function profile(): array
    {
        return [
            'id' => self::SUBJECT, 'name' => 'not-the-user-id', 'owner' => self::CONFIG['organization'],
            'phone' => '+86'.$this->phone(), 'phoneVerified' => true, 'countryCode' => 'CN',
        ];
    }

    private function prepareSubmission(array $bindings = [self::SUBJECT], bool $send = false): ServerRequestInterface
    {
        $container = $this->app()->getContainer();
        foreach ($bindings as $id) {
            $this->database()->table('login_providers')->insert(['user_id' => 2, 'provider' => 'passport', 'identifier' => $id]);
        }
        // Flarum testing resolves the locale manager before enabling extension locales.
        $container->make(LocaleManager::class)->addTranslations('en', __DIR__.'/../../../resources/locale/en.yml');
        $this->http = new MockHandler();
        $client = new Client(['handler' => HandlerStack::create($this->http)]);
        $container->when(CasdoorVerifiedPhoneResolver::class)->needs(ClientInterface::class)->give(fn () => $client);
        $sms = $this->createMock(SmsSenderInterface::class);
        $sms->expects($send ? $this->once() : $this->never())->method('send')->with($this->phone(), 'mock-notification');
        $container->instance(SmsSenderInterface::class, $sms);

        return $this->request('POST', '/api/user-erasure-requests', [
            'authenticatedAs' => 2,
            'json' => ['data' => ['attributes' => [
                'phone' => 'ignore', 'phoneVerified' => true, 'userId' => 'another-user', 'owner' => 'ignore',
                'allow_legacy_erasure_phone' => true,
            ]]],
        ]);
    }

    private function assertPrivate(string $value): void
    {
        foreach ([$this->phone(), self::CONFIG['client_secret'], base64_encode(self::CONFIG['client_id'].':'.self::CONFIG['client_secret'])] as $private) {
            $this->assertStringNotContainsString($private, $value);
        }
    }

    private function assertRejected(ServerRequestInterface $request, string $reason): void
    {
        $response = $this->send($request);
        $this->assertSame(422, $response->getStatusCode());
        $body = (string) $response->getBody();
        $this->assertPrivate($body);
        $error = json_decode($body, true)['errors'][0];
        $this->assertSame('/data/attributes/phone', $error['source']['pointer']);
        $message = $this->app()->getContainer()->make('translator')->trans('flarum-gdpr.api.'.$reason);
        $this->assertStringNotContainsString('flarum-gdpr.api.', $message);
        $this->assertSame($message, $error['detail']);
        $this->assertFalse(ErasureRequest::query()->exists());
        $this->assertNotNull(AccessToken::findValid($request->getAttribute('tests_token')));
    }

    public function test_passport_id_and_basic_auth_are_used_and_only_sms_receives_the_number(): void
    {
        $request = $this->prepareSubmission(send: true);
        $this->http->append(new Response(200, [], json_encode(['status' => 'ok', 'data' => $this->profile()])));
        $response = $this->send($request);
        $this->assertSame(201, $response->getStatusCode());
        $lookup = $this->http->getLastRequest();
        $this->assertSame('GET', $lookup->getMethod());
        $this->assertSame('https://identity.example.invalid/api/get-user?owner=test-org&userId=subject%2Bone%26part%3D2', (string) $lookup->getUri());
        $this->assertSame('Basic '.base64_encode(self::CONFIG['client_id'].':'.self::CONFIG['client_secret']), $lookup->getHeaderLine('Authorization'));
        $this->assertSame('', (string) $lookup->getBody());
        $this->assertPrivate((string) $response->getBody());
        $this->assertSame('cooling_off', ErasureRequest::query()->where('user_id', 2)->firstOrFail()->status);
        $this->assertNull(AccessToken::findValid($request->getAttribute('tests_token')));
        foreach (['users', 'gdpr_erasure', 'settings', 'notifications'] as $table) {
            $this->assertPrivate(serialize($this->database()->table($table)->get()->all()));
        }
        $this->assertPrivate((string) $this->send($this->request('GET', '/api', ['authenticatedAs' => 1]))->getBody());
    }

    public function test_legacy_opt_in_accepts_an_omitted_flag_for_notification_only(): void
    {
        $this->config('gdpr_casdoor.allow_legacy_erasure_phone', true);
        $request = $this->prepareSubmission(send: true);
        $profile = $this->profile();
        unset($profile['phoneVerified']);
        $this->http->append(new Response(200, [], json_encode(['status' => 'ok', 'data' => $profile])));

        $response = $this->send($request);
        $this->assertSame(201, $response->getStatusCode());
        $this->assertPrivate((string) $response->getBody());
        $this->assertSame('cooling_off', ErasureRequest::query()->where('user_id', 2)->firstOrFail()->status);
        $this->assertNull(AccessToken::findValid($request->getAttribute('tests_token')));
    }

    public static function legacyRejections(): array
    {
        return [
            'disabled' => [false, [], 'phone_unverified'],
            'string is not opt-in' => ['true', [], 'phone_unverified'],
            'numeric is not opt-in' => [1, [], 'phone_unverified'],
            'explicit false' => [true, ['phoneVerified' => false], 'phone_unverified'],
            'explicit null' => [true, ['phoneVerified' => null], 'phone_unverified'],
            'string flag' => [true, ['phoneVerified' => 'true'], 'phone_unverified'],
            'numeric flag' => [true, ['phoneVerified' => 1], 'phone_unverified'],
            'wrong ID' => [true, ['id' => 'different'], 'phone_unavailable'],
            'wrong organization' => [true, ['owner' => 'different'], 'phone_unavailable'],
            'missing phone' => [true, ['phone' => ''], 'phone_missing'],
            'masked phone' => [true, ['phone' => '138****0000'], 'phone_invalid'],
            'wrong region' => [true, ['countryCode' => 'US'], 'phone_invalid'],
        ];
    }

    /** @dataProvider legacyRejections */
    public function test_legacy_policy_fails_closed($option, array $changes, string $reason): void
    {
        $this->config('gdpr_casdoor.allow_legacy_erasure_phone', $option);
        $request = $this->prepareSubmission();
        $profile = $this->profile();
        unset($profile['phoneVerified']);
        $this->http->append(new Response(200, [], json_encode(['status' => 'ok', 'data' => $changes + $profile])));
        $this->assertRejected($request, $reason);
    }

    public function test_legacy_mode_cannot_replace_authentication(): void
    {
        $this->config('gdpr_casdoor.allow_legacy_erasure_phone', true);
        $request = $this->prepareSubmission([]);
        $this->database()->table('login_providers')->where('user_id', 2)->delete();

        $response = $this->send($request);
        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('/data/attributes/password', json_decode((string) $response->getBody(), true)['errors'][0]['source']['pointer']);
        $this->assertNull($this->http->getLastRequest());
        $this->assertFalse(ErasureRequest::query()->exists());
    }

    public static function invalidProfiles(): array
    {
        return [
            'wrong ID' => [['id' => 'another-user'], 'phone_unavailable'],
            'wrong organization' => [['owner' => 'another-org'], 'phone_unavailable'],
            'missing phone' => [['phone' => null], 'phone_missing'],
            'blank phone' => [['phone' => '  '], 'phone_missing'],
            'unverified' => [['phoneVerified' => false, 'emailVerified' => true], 'phone_unverified'],
            'absent flag' => [['phoneVerified' => null], 'phone_unverified'],
            'string flag' => [['phoneVerified' => 'true'], 'phone_unverified'],
            'numeric flag' => [['phoneVerified' => 1], 'phone_unverified'],
            'absent region' => [['countryCode' => null], 'phone_invalid'],
            'conflicting region' => [['countryCode' => 'US'], 'phone_invalid'],
            'foreign number' => [['phone' => '+12025550123'], 'phone_invalid'],
            'masked number' => [['phone' => '138****0000'], 'phone_invalid'],
            'unexpected phone type' => [['phone' => ['value']], 'phone_invalid'],
        ];
    }

    /** @dataProvider invalidProfiles */
    public function test_invalid_profile_never_starts_cooling_off(array $changes, string $reason): void
    {
        $request = $this->prepareSubmission();
        $profile = array_filter($changes + $this->profile(), fn ($value) => $value !== null);
        $this->http->append(new Response(200, [], json_encode(['status' => 'ok', 'data' => $profile])));
        $this->assertRejected($request, $reason);
    }

    public static function lookupFailures(): array
    {
        return [
            'timeout' => [0], 'redirect' => [302], 'forbidden' => [403], 'server error' => [503],
            'malformed' => [200, 'not json'], 'user absent' => [200, '{"status":"ok","data":null}'],
            'error envelope' => [200],
        ];
    }

    /** @dataProvider lookupFailures */
    public function test_query_failure_is_sanitized_and_not_retried(int $status, ?string $body = null): void
    {
        $request = $this->prepareSubmission();
        $sensitive = self::CONFIG['client_secret'].' '.$this->phone();
        $this->http->append($status === 0
            ? new ConnectException($sensitive, new Request('GET', self::CONFIG['endpoint']))
            : new Response($status, ['Location' => 'https://redirect.example.invalid/'], $body ?? json_encode([
                'status' => $status === 200 ? 'error' : 'ok', 'data' => $this->profile(), 'msg' => $sensitive,
            ])));
        $this->assertRejected($request, 'phone_unavailable');
        $this->assertCount(0, $this->http);
    }

    public static function invalidBindings(): array
    {
        return [
            'other provider only' => [[], 'passport_unlinked'],
            'blank subject' => [[' '], 'passport_unlinked'],
            'ambiguous' => [[self::SUBJECT, 'second'], 'passport_ambiguous'],
        ];
    }

    /** @dataProvider invalidBindings */
    public function test_no_lookup_without_unique_passport_binding(array $ids, string $reason): void
    {
        $this->assertRejected($this->prepareSubmission($ids), $reason);
        $this->assertNull($this->http->getLastRequest());
    }

    public static function invalidConfig(): array
    {
        return [
            'no credentials' => ['client_secret', false],
            'empty organization' => ['organization', ''],
            'insecure HTTP' => ['endpoint', 'http://identity.example.invalid/'],
            'embedded credentials' => ['endpoint', 'https://user:pass@identity.example.invalid/'],
            'unexpected query' => ['endpoint', 'https://identity.example.invalid/?next=elsewhere'],
        ];
    }

    /** @dataProvider invalidConfig */
    public function test_invalid_server_configuration_makes_no_request(string $field, $value): void
    {
        $this->config('gdpr_casdoor.'.$field, $value);
        $this->assertRejected($this->prepareSubmission(), 'phone_unavailable');
        $this->assertNull($this->http->getLastRequest());
    }
}
