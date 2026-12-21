<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\Tests\integration\api;

use Carbon\Carbon;
use Flarum\Gdpr\Contracts\VerifiedPhoneResolver;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\Http\AccessToken;
use Flarum\Http\RememberAccessToken;
use Flarum\Http\SessionAccessToken;
use Flarum\Locale\LocaleManager;
use Flarum\Notification\Notification;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\Command\RegisterUser;
use Flarum\User\Command\RegisterUserHandler;
use Flarum\User\Guest;
use Flarum\User\RegistrationToken;
use Flarum\User\User;
use Illuminate\Mail\Events\MessageSending;
use InvalidArgumentException;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use SmartTeachCN\AliyunSms\Contracts\SmsSenderInterface;
use SmartTeachCN\AliyunSms\Exceptions\ConfigurationException;
use SmartTeachCN\AliyunSms\Exceptions\SendFailedException;

class RequestErasureTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private const ENDPOINT = '/api/user-erasure-requests';
    private const PHONE = 'mock-verified-number';
    private const TEMPLATE = 'mock-notification-template';

    protected function setUp(): void
    {
        parent::setUp();
        $this->extension('flarum-gdpr');
        $this->setting('mail_driver', 'log');
        $this->setting('forum_title', 'Flarum Test');
        $this->setting('flarum-gdpr.erasure-sms-template', self::TEMPLATE);
        Carbon::setTestNow(Carbon::now('UTC')->startOfSecond());

        $this->prepareDatabase([
            'users' => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'moderator', 'email' => 'moderator@machine.local'] + $this->normalUser(),
            ],
            'group_user' => [
                ['user_id' => 3, 'group_id' => 4],
            ],
            'group_permission' => [
                ['permission' => 'processErasure', 'group_id' => 4],
            ],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function bindPhone(?string $phone = self::PHONE, int $userId = 2): void
    {
        $resolver = $this->createMock(VerifiedPhoneResolver::class);
        $resolver->method('forUser')->willReturnCallback(
            static fn (User $user) => $user->id === $userId ? $phone : null
        );
        $this->app()->getContainer()->instance(VerifiedPhoneResolver::class, $resolver);
    }

    private function sender(): MockObject
    {
        $sender = $this->createMock(SmsSenderInterface::class);
        $this->app()->getContainer()->instance(SmsSenderInterface::class, $sender);

        return $sender;
    }

    private function expectNotification(int $userId = 2): void
    {
        $this->bindPhone(userId: $userId);
        $this->sender()->expects($this->once())->method('send')
            ->willReturnCallback(static function (string $phone, string $templateId, array $parameters = []) {
                self::assertSame(self::PHONE, $phone);
                self::assertSame(self::TEMPLATE, $templateId);
                self::assertSame([], $parameters);

                // Time spent awaiting provider acceptance isn't part of the cooling-off period.
                Carbon::setTestNow(Carbon::now('UTC')->addSeconds(5));
            });
    }

    private function submission(?string $reason = null, ?string $password = 'too-obscure', int $userId = 2): ServerRequestInterface
    {
        $json = ['data' => ['attributes' => $reason === null ? [] : ['reason' => $reason]]];
        if ($password !== null) {
            $json['meta'] = ['password' => $password];
        }

        return $this->request('POST', self::ENDPOINT, ['authenticatedAs' => $userId, 'json' => $json]);
    }

    private function assertAccepted(ResponseInterface $response, ?string $reason = null, int $userId = 2): ErasureRequest
    {
        $this->assertSame(201, $response->getStatusCode());
        $data = json_decode((string) $response->getBody(), true)['data'];
        $this->assertSame('user-erasure-requests', $data['type']);
        $this->assertSame('cooling_off', $data['attributes']['status']);
        $this->assertArrayNotHasKey('verificationToken', $data['attributes']);

        $erasure = ErasureRequest::query()->findOrFail($data['id']);
        $this->assertSame($userId, $erasure->user_id);
        $this->assertSame('cooling_off', $erasure->status);
        $this->assertSame($reason, $erasure->reason);
        $this->assertSame(Carbon::now('UTC')->toDateTimeString(), $erasure->getRawOriginal('created_at'));
        $this->assertNull($erasure->verification_token);
        $this->assertNull($erasure->user_confirmed_at);
        $this->assertNull($erasure->confirmation_ip);
        $this->assertNull($erasure->cancelled_at);
        $this->assertNull($erasure->processed_by);
        $this->assertNull($erasure->processor_comment);
        $this->assertNull($erasure->processed_at);
        $this->assertNull($erasure->processed_mode);
        $this->assertFalse(Notification::query()->where('user_id', $userId)->where('type', 'gdpr_erasure_confirm')->exists());

        return $erasure;
    }

    private function submitExpectingRejection(ServerRequestInterface $submission): array
    {
        $requests = ErasureRequest::query()->where('user_id', 2);
        $before = $requests->first()?->getAttributes();
        $response = $this->send($submission);

        $this->assertSame(422, $response->getStatusCode());
        $error = json_decode((string) $response->getBody(), true)['errors'][0];
        $this->assertSame('validation_error', $error['code']);
        $this->assertNotEmpty($error['detail']);
        $this->assertSame($before, $requests->first()?->getAttributes());
        $this->assertNotNull(AccessToken::findValid($submission->getAttribute('tests_token')));

        return $error;
    }

    private function assertSmsFailure(string $reason, array $expectedFields = [], string $locale = 'en'): void
    {
        $container = $this->app()->getContainer();
        $locales = $container->make(LocaleManager::class);
        $locales->addTranslations($locale, __DIR__.'/../../../resources/locale/'.$locale.'.yml');
        $locales->setLocale($locale);
        $handler = new TestHandler();
        $container->make('log')->pushHandler($handler);

        $error = $this->submitExpectingRejection($this->submission('private erasure reason'));
        $this->assertSame('/data/attributes/sms', $error['source']['pointer']);
        $this->assertSame(1, preg_match('/SMS-[a-f0-9]{16}/', $error['detail'], $matches));
        $warnings = array_values(array_filter($handler->getRecords(), static fn ($record) => $record['message'] === 'gdpr.erasure.sms_failed'));
        $this->assertCount(1, $warnings);
        $context = $warnings[0]['context'];
        $this->assertSame($matches[0], $context['reference']);
        $this->assertSame($reason, $context['reason']);
        $this->assertSame($expectedFields, array_diff_key($context, ['reference' => true, 'reason' => true]));
        $publicError = json_encode($error, JSON_THROW_ON_ERROR);
        foreach ($expectedFields as $value) {
            $this->assertStringNotContainsString(json_encode($value, JSON_THROW_ON_ERROR), $publicError);
            $this->assertStringNotContainsString($value, $error['detail']);
        }
        $diagnostics = json_encode([$error, $context], JSON_THROW_ON_ERROR);
        foreach ([self::PHONE, self::TEMPLATE, 'private erasure reason', 'private-sdk-message', 'too-obscure'] as $private) {
            $this->assertStringNotContainsString($private, $diagnostics);
        }
        if ($reason === 'acceptance_unknown') {
            $this->assertStringContainsString('Do not resubmit', $error['detail']);
        } elseif ($reason === 'provider_rejected') {
            $this->assertStringContainsString($locale === 'zh-Hans' ? '短信服务商拒绝' : 'provider rejected', $error['detail']);
        }
    }

    private function assertPasswordRequired(int $userId, bool $required): void
    {
        $response = $this->send($this->request('GET', '/api', ['authenticatedAs' => $userId]));
        $this->assertSame(200, $response->getStatusCode());

        $this->assertSame($required, json_decode((string) $response->getBody(), true)['data']['attributes']['erasurePasswordRequired']);
    }

    /** @test */
    public function guest_cannot_request_erasure()
    {
        $this->sender()->expects($this->never())->method('send');
        $response = $this->send($this->request('POST', self::ENDPOINT)->withAttribute('bypassCsrfToken', true));

        $this->assertSame(401, $response->getStatusCode());
        $this->assertFalse(ErasureRequest::query()->exists());
    }

    public static function invalidPasswords(): array
    {
        return ['incorrect' => ['wrong-password'], 'omitted' => [null]];
    }

    /**
     * @test
     * @dataProvider invalidPasswords
     */
    public function local_user_must_provide_the_correct_password(?string $password)
    {
        $this->bindPhone();
        $this->sender()->expects($this->never())->method('send');
        $this->submitExpectingRejection($this->submission(password: $password));
    }

    /** @test */
    public function normal_user_starts_cooling_off_by_sms_without_confirmation_email()
    {
        $this->expectNotification();
        $this->assertPasswordRequired(2, true);
        $this->app()->getContainer()->make('events')->listen(MessageSending::class, static function () {
            self::fail('Erasure submission must not send email.');
        });

        $reason = 'I want to be forgotten';
        $this->assertAccepted($this->send($this->submission($reason)), $reason);
    }

    /** @test */
    public function submission_without_reason_invalidates_current_and_other_devices_only_for_the_requester()
    {
        $this->expectNotification();
        $session = SessionAccessToken::generate(2);
        $remember = RememberAccessToken::generate(2);
        $otherUser = RememberAccessToken::generate(3);
        $submission = $this->submission();

        $this->assertAccepted($this->send($submission));
        $this->assertNull(AccessToken::findValid($submission->getAttribute('tests_token')));
        $this->assertNull(AccessToken::findValid($session->token));
        $this->assertNull(AccessToken::findValid($remember->token));
        $this->assertNotNull(AccessToken::findValid($otherUser->token));
    }

    /** @test */
    public function oauth_registration_with_a_core_generated_password_can_submit_without_a_password()
    {
        $this->setting('allow_sign_up', '1');
        $container = $this->app()->getContainer();
        $token = RegistrationToken::generate('passport', 'external-id', ['email' => 'oauth@example.test'], []);
        $token->save();
        $user = $container->make(RegisterUserHandler::class)->handle(new RegisterUser(new Guest(), [
            'attributes' => ['username' => 'oauth', 'token' => $token->token],
        ]));
        $this->assertNotEmpty($user->password);
        $this->assertTrue($user->loginProviders()->where('provider', 'passport')->exists());

        $this->expectNotification($user->id);
        $this->assertPasswordRequired($user->id, false);
        $submission = $this->submission(password: null, userId: $user->id);
        $this->assertAccepted($this->send($submission), userId: $user->id);
    }

    public static function smsFailures(): array
    {
        return [
            'provider rejected' => ['provider_rejected', 'isv.BUSINESS_LIMIT_CONTROL', 'isv.BUSINESS_LIMIT_CONTROL', 'zh-Hans'],
            'rejection without code' => ['provider_rejected'],
            'unsafe provider text' => ['provider_rejected', "isv.ERROR\\nprivate-sdk-message"],
            'phone in provider code' => ['provider_rejected', 'isv.'.str_repeat('1', 11)],
            'acceptance unknown' => ['acceptance_unknown'],
            'missing credentials' => ['configuration'],
            'invalid signature or input' => ['invalid_argument'],
        ];
    }

    /**
     * @test
     * @dataProvider smsFailures
     */
    public function sms_failure_does_not_start_cooling_off_or_revoke_sessions(
        string $reason,
        ?string $code = null,
        ?string $expectedCode = null,
        string $locale = 'en'
    ) {
        $error = match ($reason) {
            'configuration' => new ConfigurationException('private-sdk-message'),
            'invalid_argument' => new InvalidArgumentException('private-sdk-message'),
            default => new SendFailedException($reason === 'acceptance_unknown', $code),
        };
        $this->bindPhone();
        $this->sender()->expects($this->once())->method('send')->willThrowException($error);
        $session = SessionAccessToken::generate(2);
        $remember = RememberAccessToken::generate(2);

        $this->assertSmsFailure($reason, $expectedCode === null ? [] : ['provider_code' => $expectedCode], $locale);
        $this->assertNotNull(AccessToken::findValid($session->token));
        $this->assertNotNull(AccessToken::findValid($remember->token));
    }

    public static function failureKinds(): array
    {
        return [
            'network' => ['transport_error', 'GuzzleHttp\Exception\ConnectException'],
            'TLS' => ['transport_error', 'GuzzleHttp\Exception\RequestException'],
            'runtime' => ['sdk_error', 'TypeError'],
            'malformed response' => ['invalid_response', null],
            'provider exception' => ['provider_error', 'Darabonba\OpenApi\Exceptions\ServerException'],
        ];
    }

    /** @dataProvider failureKinds */
    public function test_unknown_acceptance_includes_only_safe_failure_metadata(string $kind, ?string $type): void
    {
        if (!property_exists(SendFailedException::class, 'failureKind')) {
            $this->markTestSkipped('Installed aliyun-sms predates failure classification.');
        }

        $this->bindPhone();
        $this->sender()->expects($this->once())->method('send')->willThrowException(
            new SendFailedException(failureKind: $kind, exceptionType: $type)
        );
        $this->assertSmsFailure('acceptance_unknown', array_filter(['failure_kind' => $kind, 'exception_type' => $type]));
    }

    public function test_invalid_failure_metadata_cannot_inject_log_content(): void
    {
        if (!property_exists(SendFailedException::class, 'failureKind')) {
            $this->markTestSkipped('Installed aliyun-sms predates failure classification.');
        }

        $this->bindPhone();
        $this->sender()->expects($this->once())->method('send')->willThrowException(
            new SendFailedException(failureKind: 'private-sdk-message', exceptionType: "RuntimeException\nprivate-sdk-message")
        );
        $this->assertSmsFailure('acceptance_unknown');
    }

    public static function providerDetails(): array
    {
        return [
            'rejected' => [false, '触发业务流控', 'request-403', [
                'provider_request_id' => 'request-403', 'provider_message' => '触发业务流控',
            ]],
            'unknown acceptance' => [true, 'Service unavailable', 'B1A24122-57D5-4FA1-9EA7-65B14E0E2D51', [
                'provider_request_id' => 'B1A24122-57D5-4FA1-9EA7-65B14E0E2D51', 'provider_message' => 'Service unavailable',
            ]],
            'request id only' => [true, null, 'request-500', ['provider_request_id' => 'request-500']],
            'message only' => [false, 'Invalid signature', null, ['provider_message' => 'Invalid signature']],
            'multiline message' => [false, "Denied\nprivate-sdk-message", 'request-400', ['provider_request_id' => 'request-400']],
            'invalid request id' => [false, 'Denied', "request\rid", ['provider_message' => 'Denied']],
            'echoed inputs' => [false, 'Invalid '.self::TEMPLATE, self::PHONE, []],
            'sensitive text' => [false, 'AccessKeySecret=private-sdk-message', str_repeat('x', 129), []],
            'phone number' => [false, 'Phone: '.str_repeat('1', 11), str_repeat('1', 11), []],
            'credential error without a credential' => [false, 'The AccessKey ID does not exist.', null, [
                'provider_message' => 'The AccessKey ID does not exist.',
            ]],
            'long message' => [false, str_repeat('长', 513), null, []],
        ];
    }

    /** @dataProvider providerDetails */
    public function test_provider_details_are_filtered_independently_and_never_returned(
        bool $unknown,
        ?string $message,
        ?string $requestId,
        array $expected
    ): void {
        if (!property_exists(SendFailedException::class, 'providerMessage')) {
            $this->markTestSkipped('Installed aliyun-sms predates structured diagnostics.');
        }

        $this->bindPhone();
        $code = $unknown ? 'InternalError' : 'isv.BUSINESS_LIMIT_CONTROL';
        $this->sender()->expects($this->once())->method('send')
            ->willThrowException(new SendFailedException($unknown, $code, $message, $requestId));

        $this->assertSmsFailure($unknown ? 'acceptance_unknown' : 'provider_rejected', ['provider_code' => $code] + $expected);
    }

    /** @test */
    public function user_without_a_verified_phone_cannot_submit()
    {
        $this->bindPhone(null);
        $this->sender()->expects($this->never())->method('send');
        $this->submitExpectingRejection($this->submission());
    }

    /** @test */
    public function local_password_does_not_replace_a_passport_binding()
    {
        $this->sender()->expects($this->never())->method('send');
        $this->submitExpectingRejection($this->submission());
    }

    /** @test */
    public function missing_sms_template_prevents_submission()
    {
        $this->setting('flarum-gdpr.erasure-sms-template', '');
        $this->bindPhone();
        $this->sender()->expects($this->never())->method('send');
        $this->assertSmsFailure('template_missing');
    }

    /** @test */
    public function missing_sms_sender_prevents_submission()
    {
        $this->bindPhone();
        $this->assertFalse($this->app()->getContainer()->bound(SmsSenderInterface::class));
        $this->assertSmsFailure('sender_missing');
    }

    /** @test */
    public function duplicate_submission_does_not_resend_sms_or_restart_cooling_off()
    {
        $this->bindPhone();
        $this->sender()->expects($this->never())->method('send');
        ErasureRequest::query()->create([
            'user_id' => 2,
            'status' => 'cooling_off',
            'reason' => 'Original reason',
            'created_at' => Carbon::now('UTC')->subDays(2),
        ]);

        $this->submitExpectingRejection($this->submission('New reason'));
    }

    /** @test */
    public function resubmitting_a_cancelled_request_starts_a_fresh_cooling_off_period()
    {
        $this->expectNotification();
        $cancelled = ErasureRequest::query()->create([
            'user_id' => 2,
            'status' => 'cancelled',
            'reason' => 'Old reason',
            'created_at' => Carbon::now('UTC')->subDays(10),
            'cancelled_at' => Carbon::now('UTC')->subDays(9),
            'confirmation_ip' => '192.0.2.1',
        ]);

        $new = $this->assertAccepted($this->send($this->submission()));
        $this->assertSame($cancelled->id, $new->id);
    }

    /** @test */
    public function moderator_with_permission_does_not_see_requests_in_cooling_off()
    {
        $this->expectNotification();
        $this->assertAccepted($this->send($this->submission()));
        $response = $this->send($this->request('GET', self::ENDPOINT, ['authenticatedAs' => 3]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([], json_decode((string) $response->getBody(), true)['data']);
    }
}
