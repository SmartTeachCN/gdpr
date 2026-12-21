<?php

namespace Flarum\Gdpr;

use Flarum\Foundation\Config;
use Flarum\Foundation\ValidationException;
use Flarum\Gdpr\Contracts\VerifiedPhoneResolver;
use Flarum\User\User;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use InvalidArgumentException;
use SmartTeachCN\AliyunSms\Phone;
use Symfony\Contracts\Translation\TranslatorInterface;

final class CasdoorVerifiedPhoneResolver implements VerifiedPhoneResolver
{
    public function __construct(
        private Config $config,
        private ClientInterface $http,
        private TranslatorInterface $translator
    ) {
    }

    public function forUser(User $user): ?string
    {
        // FoF Passport stores the resource owner's id, not the login_providers row id.
        // A forum user can have multiple Passport bindings. Never pick one by recency.
        $ids = $user->loginProviders()->where('provider', 'passport')->limit(2)->pluck('identifier');
        if ($ids->count() > 1) {
            throw $this->error('passport_ambiguous');
        }
        $id = $ids->first();
        if (!is_string($id) || trim($id) === '') {
            throw $this->error('passport_unlinked');
        }

        $profile = $this->lookup($id);
        $phone = $profile['phone'] ?? null;
        if ($phone === null || (is_string($phone) && trim($phone) === '')) {
            return null;
        }
        // Legacy Casdoor omits the field entirely. A present value must still be boolean true.
        $legacyRecipient = !array_key_exists('phoneVerified', $profile)
            && $this->config['gdpr_casdoor.allow_legacy_erasure_phone'] === true;
        if (!$legacyRecipient && ($profile['phoneVerified'] ?? null) !== true) {
            throw $this->error('phone_unverified');
        }
        if (!is_string($phone) || !in_array($profile['countryCode'] ?? null, ['CN', '86', '+86'], true)) {
            throw $this->error('phone_invalid');
        }

        try {
            return Phone::normalize($phone);
        } catch (InvalidArgumentException) {
            throw $this->error('phone_invalid');
        }
    }

    private function lookup(string $id): array
    {
        $settings = $this->config['gdpr_casdoor'];
        foreach (['endpoint', 'organization', 'client_id', 'client_secret'] as $key) {
            if (!is_string($settings[$key] ?? null) || trim($settings[$key]) === '') {
                throw $this->error('phone_unavailable');
            }
        }

        $endpoint = $settings['endpoint'];
        $url = parse_url($endpoint);
        if (!filter_var($endpoint, FILTER_VALIDATE_URL) || ($url['scheme'] ?? null) !== 'https'
            || isset($url['user']) || isset($url['query']) || isset($url['fragment'])
            || str_contains($settings['client_id'], ':')) {
            throw $this->error('phone_unavailable');
        }

        $owner = $settings['organization'];
        try {
            $response = $this->http->request('GET', rtrim($endpoint, '/').'/api/get-user', [
                'auth'            => [$settings['client_id'], $settings['client_secret'], 'basic'],
                'query'           => ['owner' => $owner, 'userId' => $id],
                'headers'         => ['Accept' => 'application/json'],
                'allow_redirects' => false,
                'http_errors'     => false,
                'connect_timeout' => 2,
                'timeout'         => 5,
            ]);
        } catch (GuzzleException|InvalidArgumentException) {
            // Do not propagate request headers, response bodies or provider messages.
            throw $this->error('phone_unavailable');
        }

        if ($response->getStatusCode() !== 200) {
            throw $this->error('phone_unavailable');
        }
        $result = json_decode((string) $response->getBody(), true);
        $profile = $result['data'] ?? null;
        if (($result['status'] ?? null) !== 'ok' || !is_array($profile)
            || ($profile['id'] ?? null) !== $id || ($profile['owner'] ?? null) !== $owner) {
            throw $this->error('phone_unavailable');
        }

        return $profile;
    }

    private function error(string $key): ValidationException
    {
        return new ValidationException(['phone' => $this->translator->trans('flarum-gdpr.api.'.$key)]);
    }
}
