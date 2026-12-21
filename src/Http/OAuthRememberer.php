<?php

namespace Flarum\Gdpr\Http;

use Flarum\Gdpr\CancelOnLogin;
use Flarum\Http\CookieFactory;
use Flarum\Http\RememberAccessToken;
use Flarum\Http\Rememberer;
use Psr\Http\Message\ResponseInterface;

/** Only injected into Core's OAuth ResponseFactory, never cookie restoration. */
final class OAuthRememberer extends Rememberer
{
    public function __construct(CookieFactory $cookie, private CancelOnLogin $login)
    {
        parent::__construct($cookie);
    }

    public function remember(ResponseInterface $response, RememberAccessToken $token): ResponseInterface
    {
        $response = parent::remember($response, $token);
        $this->login->cancel($token);

        return $response;
    }
}
