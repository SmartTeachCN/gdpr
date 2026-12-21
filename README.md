# GDPR or PII management

This extension allows users increasing control over their data.

### Requirements

- `flarum/core` `^1.8.6`. This fork still uses 1.x API controllers, serializers and JavaScript. Do not install it on 2.x without porting those layers.
- PHP 8.1+ for the SMS integration. Use the reviewed fork, not the upstream package of the same name.

### Installation or update

Configure Composer repositories for this fork and the private `smartteachcn/aliyun-sms` package in the **forum root**. Pin reviewed revisions. Composer does not inherit repositories from extensions. Install both packages, enable `smartteachcn-aliyun-sms` and configure its credentials and default signature there. Do not put credentials in GDPR.

Before accepting requests:

1. Configure the server-side Casdoor lookup below. Confirm that the deployed Passport identity and the Casdoor user ID match before enabling requests. An existing site binding of `Flarum\Gdpr\Contracts\VerifiedPhoneResolver` takes precedence over the default Casdoor resolver.
2. Enable anonymization. In the GDPR settings enter the approved **notification** template ID (`flarum-gdpr.erasure-sms-template`); use a static template with no variables describing the seven-day deadline and login cancellation. Missing binding, missing configuration or a send error returns HTTP 422 without starting a timer. Acceptance means the provider accepted the send, not guaranteed delivery. Never automatically retry an unknown SMS outcome.
3. Back up the database and assets. Pause old scheduler and queue workers; inspect outstanding erasure jobs before upgrading. Run `php flarum migrate` and `php flarum cache:clear`, then restart workers on the new code. Do not run old workers against the new state.
4. Run `php flarum schedule:run` **every minute** from the forum root under the forum account, e.g. `* * * * * cd /path/to/forum && php flarum schedule:run`. Check `php flarum schedule:list`. `php flarum gdpr:process-erase-requests` also executes due erasures immediately; it is not a dry run. Keep web and CLI clocks synchronized (UTC), use transactional InnoDB tables and shared session/cache storage on multi-node sites.

### Troubleshooting SMS failures

For an HTTP 422 error at `/data/attributes/sms`, search the forum's `storage/logs/flarum-*.log` (or your configured log sink) for the `SMS-…` reference shown to the user. The `gdpr.erasure.sms_failed` warning includes a `reason`:

- `sender_missing` / `template_missing`: check that the SMS extension is enabled and the GDPR notification template is configured.
- `configuration` / `invalid_argument`: check the SMS credentials, signature and input format. The request may not have reached Aliyun.
- `provider_rejected`: check `provider_code` against the Aliyun SMS error codes.
- `acceptance_unknown`: check the provider's send records before retrying. A notification may already have been accepted.

The `SMS-…` reference is generated locally. The warning can also include these server-only fields:

- `provider_code`: Aliyun `Code`.
- `provider_request_id`: Aliyun `RequestId`. Use it to trace the request with Aliyun; it is not a delivery receipt or `BizId`.
- `provider_message`: the filtered, single-line Aliyun `Message`, not the SMS body or the raw SDK exception.
- `failure_kind`: `provider_error` (Aliyun error), `transport_error` (network or TLS), `sdk_error` (local SDK or runtime), or `invalid_response` (malformed response or missing code).
- `exception_type`: the underlying exception class, when available, without the exception text or trace.

These additional diagnostics require [aliyun-sms with structured diagnostics](https://github.com/SmartTeachCN/aliyun-sms/pull/1). Older senders still work. Missing or unsafe fields are omitted independently. `failure_kind` explains the source, not whether a send was accepted. For `acceptance_unknown` check delivery records even if `failure_kind` is `provider_error`. Keep logs restricted to operators and share only the local reference with users. These failures leave the cooling period and sessions unchanged.

### Casdoor phone lookup

Add this entry to the forum's server-only `config.php` return array. Supply the four environment variables to the PHP worker from your secret manager. Never add them to the GDPR admin settings or frontend. Use an HTTPS service base URL without `/api`, credentials, query or fragment. The organization is the Casdoor **owner**, not its display name.

```php
'gdpr_casdoor' => [
    'endpoint' => getenv('CASDOOR_ENDPOINT'),
    'organization' => getenv('CASDOOR_ORGANIZATION'),
    'client_id' => getenv('CASDOOR_CLIENT_ID'),
    'client_secret' => getenv('CASDOOR_CLIENT_SECRET'),
    'allow_legacy_erasure_phone' => false,
],
```

The application needs permission to read the intended organization's users and their unmasked phone fields. The resolver makes one Basic-authenticated `GET /api/get-user?owner=…&userId=…` without following redirects. It does not write to Casdoor, store the number in Flarum, or return the profile to the browser. There is no database migration for this integration.

**Deployment checks:** verify the deployed image tag/digest and a redacted response from an authorized test environment. [Casdoor v1.833.0 `/api/user`](https://github.com/casdoor/casdoor/blob/v1.833.0/controllers/account.go#L516-L533) returns `User.Id` in `id` for [FoF Passport 1.1.1](https://github.com/FriendsOfFlarum/passport/blob/1.1.1/src/ResourceOwner.php). Verify `fof-passport.app_user_url` and any custom resource-owner field mapping: `/api/userinfo` uses `sub` instead. Only one `passport` binding is accepted; `login_providers.identifier` must be the exact Casdoor user ID, not `owner/name`, a username, or the Flarum ID. Resolve multiple bindings manually.

[GetUser](https://github.com/casdoor/casdoor/blob/v1.833.0/controllers/user.go#L145-L241) must return HTTP 200, `status: "ok"` and `data.id` / `data.owner` matching the request. A valid string `phone` and mainland `countryCode` (`CN`, `86` or `+86`) are required in both modes. Masked or invalid numbers and lookup errors stop submission before SMS or logout.

**Strict by default.** Only JSON `phoneVerified: true` is accepted. On a legacy deployment that enforces SMS verification, explicitly set `gdpr_casdoor.allow_legacy_erasure_phone` to PHP boolean `true` in the server configuration above. This permits an **absent** `phoneVerified` field only for sending the account closure notification. A present `false`, `null`, number or string still fails. Omit the option or set it to `false` to restore strict mode. No password, OAuth or login checks change.

[Casdoor v1.833.0](https://github.com/casdoor/casdoor/blob/v1.833.0/object/user.go#L66-L72) does not store this flag. Its [signup path](https://github.com/casdoor/casdoor/blob/v1.833.0/controllers/account.go#L155-L169) checks a supplied number when Phone is visible and verification is enabled; [self-service binding and changes](https://github.com/casdoor/casdoor/blob/v1.833.0/controllers/verification.go#L366-L453) check a code sent to the destination. Review administrator edits, imports and upstream identity-provider numbers separately. The exception is not proof that any particular number was verified. Disable it when the provider starts reporting verification status.

### Use

All forum users now have a `Personal Data` section within their account settings page:

![image](https://github.com/flarum/gdpr/assets/16573496/4e469956-709f-4ba3-a5fe-d3fcb0401b73)

Users can export their data or request account erasure. Native users confirm their password. As in the existing fork, an authenticated account linked to a login provider does not have to supply a local password: Core also stores a random password hash for passwordless registrations and does not distinguish it from a chosen one.

After SMS acceptance, existing access tokens are revoked. No email link or SMS code is required. Signing in via the forum login form or a Core OAuth `ResponseFactory` callback (including FoF Passport 1.1.1) **before** 168 hours cancels the request and shows a notice. Restored sessions, API calls and token activity do not. Custom SSO paths that bypass Core's factory need separate integration.

At 168 hours the next scheduler run anonymizes the account using registered GDPR data types, even if the default for manual deletions is hard deletion. Posts remain under an anonymous identity; this does not redact personal details typed into post bodies. Processing is synchronous, not queued. Monitor command failures and logs: failed database changes roll back and retry on the next run. Filesystem changes and external listeners cannot be rolled back; custom processors must be idempotent. A failed completion email is logged without repeating erasure.

#### Upgrading existing requests

`2026_12_21_000000_retire_email_confirmation` is a data migration only. It invalidates old verification links and cancels outstanding `awaiting_user_confirmation` rows; users must apply again. Already confirmed requests stay available for manual review only. Only new `cooling_off` rows use `created_at` as the SMS acceptance time. Processed/manual/cancelled records are not rescheduled. Rolling back cancels pending cooling periods and cannot restore retired links. Older code can again auto-process old confirmed rows after 30 days: review them before restarting any older scheduler. The daily `gdpr:clear-confirmation-ips` task still clears historical confirmation IPs after 90 days.

#### Specifying which queue to use
If your forum runs multiple queues, ie `low` and `high`, you may specify which queue jobs for this extension are run on in your skeleton's `extend.php` file:

```php
Flarum\Gdpr\Jobs\GdprJob::$onQueue = 'low';

return [
    ... your current extenders,
];
```

### For developers

You can easily register a new Data type, remove an existing Data type, or exclude specific columns from the user table during export by leveraging the `Flarum\Gdpr\Extend\UserData` extender. Ensure that you wrap the GDPR extender in a conditional extend, so that forum owners can choose if they want to enable GDPR functionality or not. This functionality requires `flarum/core` `v1.8.6` or higher, so that should be set as your extension's minimum requirement.

#### Registering a new Data Type:

Your data type class should implement the `Flarum\Gdpr\Contracts\DataType`:
```php
<?php

use Flarum\Gdpr\Extend\UserData;
use Flarum\Extend;

return [
    (new Extend\Conditional())
        ->whenExtensionEnabled('flarum-gdpr', fn () => [
            (new UserData())
                ->addType(Your\Own\DataType::class),

            ... other conditional extenders as required ...
        ]),
];
```

The implementation you create needs a export method, it will receive a ZipArchive resource.
You can use that to add any strings or actual files to the archive. Make sure to properly
name the file and always prefix it with your extension slug (flarum-something-filename).

#### Removing a Data Type:
If for any reason you want to exclude a certain DataType from the export:
```php
use Flarum\Gdpr\Extend\UserData;
use Flarum\Extend;

return [
    (new Extend\Conditional())
        ->whenExtensionEnabled('flarum-gdpr', fn () => [
            (new UserData())
                ->removeType(Your\Own\DataType::class),

            ... other conditional extenders as required ...
        ]),
];
```

#### Redacting specific user table columns from exports:

By default, the `User` data type exports all columns from the `users` table except `id`, `password`, `groups`, and `anonymized`. If your extension adds a column to the `users` table that should not appear in the export (e.g. a sensitive internal token), you can register it via `removeUserColumns()`.

The column's value will be **set to `null` on the in-memory user object** before the export ZIP is generated — the column still appears in `user.json` but with a `null` value. This is visible in the admin GDPR overview under "User Table Data".

```php
use Flarum\Gdpr\Extend\UserData;

return [
    (new Extend\Conditional())
        ->whenExtensionEnabled('flarum-gdpr', fn () => [
            (new UserData())
                ->removeUserColumns(['column1', 'column2']),

            ... other conditional extenders as required ...
        ]),
];
```

#### PII fields and anonymized contexts

##### What is an "anonymized context"?

Some extensions need to share Flarum data with external systems — for example, publishing events to a message broker, syncing to a search index, or sending webhooks. In these scenarios there are typically two audiences:

- **Full-data consumers** — internal systems that are authorised to process PII (e.g. a private analytics pipeline).
- **Anonymized consumers** — systems where PII must not appear (e.g. a public event stream, a third-party integration, or any consumer that doesn't need identifying information).

An "anonymized context" is any such output where PII keys must be redacted before the data leaves the application. For example, [glowingblue/rabbit-dispatcher](https://github.com/glowingblue/rabbit-dispatcher) publishes Flarum events to RabbitMQ on two exchanges simultaneously: one with full payloads, and one with all PII keys replaced by `[redacted]`. The PII key list comes from `flarum/gdpr` so that every registered extension's sensitive fields are automatically covered.

The GDPR admin page ("User Table Data" section) shows which fields are currently registered as PII, giving admins visibility into what will be redacted.

##### Declaring PII fields on your data type

If your extension stores personally identifiable information, declare which keys are PII by overriding `piiFields()` on your data type class. This is the preferred approach — the declaration lives alongside your `anonymize()` logic, and the keys are automatically included in the PII registry as soon as your type is registered.

```php
use Flarum\Gdpr\Data\Type;

class MyData extends Type
{
    public static function piiFields(): array
    {
        return ['custom_field', 'another_pii_field'];
    }

    // ... export(), anonymize(), delete() ...
}
```

##### Declaring PII fields without a data type

If your extension stores PII in a field that doesn't belong to any registered data type (e.g. a column on a model you don't export via GDPR), register the keys via the `UserData` extender instead:

```php
use Flarum\Gdpr\Extend\UserData;

return [
    (new Extend\Conditional())
        ->whenExtensionEnabled('flarum-gdpr', fn () => [
            (new UserData())
                ->addPiiKeysForSerialization(['custom_field', 'another_pii_field']),
        ]),
];
```

##### Building an anonymized context (consuming the PII list)

If you are building an extension that serializes Flarum data for an external system and want to support PII redaction, resolve the PII key list from `DataProcessor` at runtime. Always check whether `flarum-gdpr` is enabled first and provide your own fallback for when it is not:

```php
use Flarum\Extension\ExtensionManager;
use Flarum\Gdpr\DataProcessor;

$extensions = resolve(ExtensionManager::class);

if ($extensions->isEnabled('flarum-gdpr')) {
    $piiKeys = resolve(DataProcessor::class)->getPiiKeysForSerialization();
} else {
    // Fallback covering common fields — used when flarum/gdpr is not installed.
    $piiKeys = ['email', 'username', 'ip_address', 'last_ip_address'];
}

// Recursively redact PII from your serialized payload before sending externally.
$anonymizedPayload = redactKeys($payload, $piiKeys);
```

`getPiiKeysForSerialization()` aggregates fields declared by all registered data types (via `piiFields()`) plus any extras registered via `addPiiKeysForSerialization()`. This means every enabled extension that participates in the GDPR registry contributes its PII fields automatically — your consumer code doesn't need to know about them individually.

### Flarum extensions

These are the known extensions which offer GDPR data integration with this extension. Don't see a required extension listed? Contact the author to request it

- [2FA](https://github.com/imorland/flarum-ext-twofactor), since `1.1.3`
- [Boring Avatars](https://github.com/imorland/flarum-ext-boring-avatars), since `1.0.1`
- [FoF Ban IPs](https://github.com/FriendsOfFlarum/ban-ips), since `1.1.2`
- [FoF Drafts](https://github.com/FriendsOfFlarum/drafts), since `1.2.12`
- [FoF Follow Tags](https://github.com/FriendsOfFlarum/follow-tags), since `1.2.7`
- [FoF Terms](https://github.com/FriendsOfFlarum/terms), since `1.4.0`
- [FoF Upload](https://github.com/FriendsOfFlarum/upload), since `1.5.6`
- [FoF User Bio](https://github.com/FriendsOfFlarum/user-bio), since `1.4.1`
- [Follow Users](https://github.com/imorland/follow-users), since `1.4.10`

### FAQ & Recommendations

- Generating the zip archive can be pushed to queue functionality. This is exceptionally important on larger communities and with more extensions that work with the gdpr extension to allow data exports.
