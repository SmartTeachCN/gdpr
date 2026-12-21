<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\Api\Controller;

use Flarum\Api\Controller\AbstractCreateController;
use Flarum\Foundation\ValidationException;
use Flarum\Gdpr\Api\Serializer\RequestErasureSerializer;
use Flarum\Gdpr\RequestErasure;
use Flarum\Http\RequestUtil;
use Flarum\Http\SessionAuthenticator;
use Illuminate\Support\Arr;
use Psr\Http\Message\ServerRequestInterface;
use Tobscure\JsonApi\Document;

class CreateErasureRequestController extends AbstractCreateController
{
    public $serializer = RequestErasureSerializer::class;

    public function __construct(private RequestErasure $erasure, private SessionAuthenticator $authenticator)
    {
    }

    public function data(ServerRequestInterface $request, Document $document)
    {
        $actor = RequestUtil::getActor($request);
        $actor->assertRegistered();

        $body = $request->getParsedBody();
        $reason = Arr::get($body, 'data.attributes.reason');
        if ($reason !== null && (!is_string($reason) || strlen($reason) > 65535)) {
            throw new ValidationException(['reason' => 'Invalid erasure reason.']);
        }
        $password = Arr::get($body, 'meta.password');
        $erasure = $this->erasure->submit($actor, is_string($password) ? $password : '', $reason);

        if ($session = $request->getAttribute('session')) {
            $this->authenticator->logOut($session);
            $session->put('gdprErasureSubmitted', true);
        }

        return $erasure;
    }
}
