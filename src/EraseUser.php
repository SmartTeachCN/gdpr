<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr;

use Flarum\Foundation\ValidationException;
use Flarum\Gdpr\Events\Erased;
use Flarum\Gdpr\Events\Erasing;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\Gdpr\Notifications\ErasureCompletedBlueprint;
use Flarum\Http\UrlGenerator;
use Flarum\Locale\LocaleManager;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Mail\Message;
use Symfony\Contracts\Translation\TranslatorInterface;

final class EraseUser
{
    public function __construct(
        private DataProcessor $processor,
        private Dispatcher $events,
        LocaleManager $locales,
        private Factory $filesystem,
        private SettingsRepositoryInterface $settings,
        private UrlGenerator $url
    ) {
        // CLI workers do not run the HTTP locale middleware.
        $this->translator = $locales->getTranslator();
    }

    private TranslatorInterface $translator;

    public function erase(ErasureRequest $request, User $user): Erased
    {
        $mode = $request->processed_mode;
        if (!in_array($mode, [ErasureRequest::MODE_ANONYMIZATION, ErasureRequest::MODE_DELETION], true)
            || !$this->settings->get('flarum-gdpr.allow-'.$mode)) {
            throw new ValidationException(['mode' => 'Erasure mode is not enabled.']);
        }

        $username = $user->getDisplayNameAttribute();
        $email = $user->email;
        $this->events->dispatch(new Erasing($request));

        foreach ($this->processor->types() as $type => $extension) {
            $data = new $type($user, $request, $this->filesystem, $this->settings, $this->url, $this->translator);
            if ($mode === ErasureRequest::MODE_ANONYMIZATION) {
                $data->anonymize();
            } else {
                $data->delete();
            }
        }

        $event = new Erased($username, $email, $mode, $user);
        $this->events->dispatch($event);

        return $event;
    }

    public function notify(ErasureRequest $request, Erased $event, Mailer $mailer): void
    {
        $blueprint = new ErasureCompletedBlueprint($request, $event->username, $event->mode);
        $mailer->send(
            $blueprint->getEmailView(),
            $blueprint->getData(),
            function (Message $message) use ($event, $blueprint) {
                $message->to($event->email, $event->username)
                    ->subject($blueprint->getEmailSubject($this->translator));
            }
        );
    }
}
