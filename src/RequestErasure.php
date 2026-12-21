<?php

namespace Flarum\Gdpr;

use Carbon\Carbon;
use Flarum\Foundation\ValidationException;
use Flarum\Gdpr\Contracts\VerifiedPhoneResolver;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use SmartTeachCN\AliyunSms\Contracts\SmsSenderInterface;
use SmartTeachCN\AliyunSms\Exceptions\ConfigurationException;
use SmartTeachCN\AliyunSms\Exceptions\SendFailedException;
use Symfony\Contracts\Translation\TranslatorInterface;

final class RequestErasure
{
    public function __construct(
        private ConnectionInterface $db,
        private SettingsRepositoryInterface $settings,
        private TranslatorInterface $translator,
        private VerifiedPhoneResolver $phones,
        private LoggerInterface $log,
        private ?SmsSenderInterface $sms = null
    ) {
    }

    public static function requiresPassword(User $user): bool
    {
        // Core generates a random password for provider registrations without a password.
        return !$user->loginProviders()->exists();
    }

    public function submit(User $actor, string $password, ?string $reason): ErasureRequest
    {
        // The user row also serializes first submissions (no erasure row yet).
        // Never retry this transaction automatically: the SMS is an external side effect.
        return $this->db->transaction(function () use ($actor, $password, $reason) {
            $user = User::query()->lockForUpdate()->findOrFail($actor->id);
            if (self::requiresPassword($user) && !$user->checkPassword($password)) {
                throw $this->error('password', 'incorrect_password');
            }

            $request = ErasureRequest::query()->where('user_id', $user->id)->lockForUpdate()->first();
            if ($user->anonymized || ($request && $request->status !== ErasureRequest::STATUS_CANCELLED)) {
                throw $this->error('user', 'already_requested');
            }
            if (!$this->settings->get('flarum-gdpr.allow-anonymization')) {
                throw $this->error('user', 'anonymization_disabled');
            }

            $this->notify($user);

            $request ??= new ErasureRequest();
            $request->fill([
                'user_id'           => $user->id,
                'status'            => ErasureRequest::STATUS_COOLING_OFF,
                'created_at'        => Carbon::now('UTC'),
                'reason'            => $reason,
                'cancelled_at'      => null,
                'verification_token' => null,
                'user_confirmed_at' => null,
                'confirmation_ip'   => null,
                'processed_at'      => null,
                'processed_mode'    => null,
                'processed_by'      => null,
                'processor_comment' => null,
            ])->save();

            $user->accessTokens()->delete();

            return $request;
        });
    }

    private function notify(User $user): void
    {
        $template = trim((string) $this->settings->get('flarum-gdpr.erasure-sms-template'));
        if (!$this->sms) {
            throw $this->smsError('sender_missing');
        }
        if ($template === '') {
            throw $this->smsError('template_missing');
        }

        $phone = $this->phones->forUser($user);
        if ($phone === null || trim($phone) === '') {
            throw $this->error('phone', 'phone_missing');
        }

        try {
            $this->sms->send($phone, $template);
        } catch (ConfigurationException) {
            throw $this->smsError('configuration');
        } catch (InvalidArgumentException) {
            throw $this->smsError('invalid_argument');
        } catch (SendFailedException $e) {
            throw $this->smsError(
                $e->outcomeUnknown ? 'acceptance_unknown' : 'provider_rejected',
                $this->providerDiagnostics($e, $phone, $template)
            );
        }
    }

    /** @return array<string, string> */
    private function providerDiagnostics(SendFailedException $failure, string $phone, string $template): array
    {
        // Older aliyun-sms releases only expose providerCode. Never log the exception itself.
        $fields = [];
        $kind = $failure->failureKind ?? null;
        if (in_array($kind, ['provider_error', 'transport_error', 'sdk_error', 'invalid_response'], true)) {
            $fields['failure_kind'] = $kind;
        }
        $type = $failure->exceptionType ?? null;
        if ($type !== null && strlen($type) <= 192 && preg_match('/^[A-Za-z_]\w*(?:\\\\[A-Za-z_]\w*)*$/D', $type)
            && !preg_match('/[0-9]{11}/', $type)) {
            $fields['exception_type'] = $type;
        }

        $code = $failure->providerCode;
        if ($code !== null && preg_match('/^[A-Za-z][A-Za-z0-9_.-]{0,79}$/D', $code)
            && !preg_match('/[0-9]{11}/', $code)) {
            $fields['provider_code'] = $code;
        }

        $requestId = $failure->requestId ?? null;
        if ($requestId !== null && preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $requestId)
            && !preg_match('/[0-9]{11}/', $requestId)
            && !str_contains($requestId, $phone) && !str_contains($requestId, $template)) {
            $fields['provider_request_id'] = $requestId;
        }

        $message = $failure->providerMessage ?? null;
        if ($message !== null && trim($message) !== '' && preg_match('/^[^\p{C}\p{Zl}\p{Zp}]{1,512}$/uD', $message)
            && !str_contains($message, $phone) && !str_contains($message, $template)
            && !preg_match('/[0-9]{11}|@|https?:|LTAI[A-Za-z0-9]{12}|accesskey\s*(?:id)?\s*[:=]|securitytoken|authorization|secret|password|templateparam/i', $message)) {
            $fields['provider_message'] = $message;
        }

        return $fields;
    }

    private function smsError(string $reason, array $diagnostics = []): ValidationException
    {
        $reference = 'SMS-'.bin2hex(random_bytes(8));
        $this->log->warning('gdpr.erasure.sms_failed', ['reference' => $reference, 'reason' => $reason] + $diagnostics);

        $key = match ($reason) {
            'provider_rejected' => 'sms_rejected',
            'acceptance_unknown' => 'sms_unknown',
            default => 'sms_unavailable',
        };

        return new ValidationException([
            'sms' => $this->translator->trans('flarum-gdpr.api.'.$key, ['{reference}' => $reference]),
        ]);
    }

    private function error(string $field, string $key): ValidationException
    {
        return new ValidationException([$field => $this->translator->trans('flarum-gdpr.api.'.$key)]);
    }
}
