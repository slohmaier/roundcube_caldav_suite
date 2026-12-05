<?php

namespace Slohmaier\CalDAVSuite;

use Sabre\DAV\Client;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface;

/**
 * sabre/dav client authenticating with an OIDC bearer token instead of
 * basic-auth credentials. All DAV operations (propFind/propPatch/options/
 * request) funnel through send(), so injecting the header there covers
 * every request uniformly.
 */
class BearerDAVClient extends Client
{
    private string $bearerToken;

    /** @param array<string, mixed> $settings */
    public function __construct(array $settings, string $bearerToken)
    {
        $this->bearerToken = $bearerToken;
        parent::__construct($settings);
    }

    public function send(RequestInterface $request): ResponseInterface
    {
        $request->setHeader('Authorization', 'Bearer ' . $this->bearerToken);

        return parent::send($request);
    }
}
