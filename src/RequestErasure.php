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
        private ?VerifiedPhoneResolver $phones = null,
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
        if (!$this->phones) {
            throw $this->error('phone', 'phone_unavailable');
        }
        $phone = $this->phones->forUser($user);
        if ($phone === null || trim($phone) === '') {
            throw $this->error('phone', 'phone_missing');
        }
        $template = trim((string) $this->settings->get('flarum-gdpr.erasure-sms-template'));
        if (!$this->sms || $template === '') {
            throw $this->error('sms', 'sms_unavailable');
        }

        try {
            $this->sms->send($phone, $template);
        } catch (ConfigurationException $e) {
            throw $this->error('sms', 'sms_unavailable');
        } catch (InvalidArgumentException|SendFailedException $e) {
            throw $this->error('sms', 'sms_failed');
        }
    }

    private function error(string $field, string $key): ValidationException
    {
        return new ValidationException([$field => $this->translator->trans('flarum-gdpr.api.'.$key)]);
    }
}
