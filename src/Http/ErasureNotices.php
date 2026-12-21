<?php

namespace Flarum\Gdpr\Http;

use Flarum\Frontend\Document;
use Flarum\Gdpr\CancelOnLogin;
use Flarum\Http\RequestUtil;
use Illuminate\Contracts\Cache\Repository;
use Psr\Http\Message\ServerRequestInterface;

final class ErasureNotices
{
    public function __construct(private Repository $cache)
    {
    }

    public function __invoke(Document $document, ServerRequestInterface $request): void
    {
        $session = $request->getAttribute('session');
        if (RequestUtil::getActor($request)->isGuest()) {
            if ($session->pull('gdprErasureSubmitted')) {
                $document->payload['gdprErasureSubmitted'] = true;
            }
        } elseif (($token = $session->get('access_token')) && $this->cache->pull(CancelOnLogin::noticeKey($token))) {
            $document->payload['gdprErasureCancelled'] = true;
        }
    }
}
