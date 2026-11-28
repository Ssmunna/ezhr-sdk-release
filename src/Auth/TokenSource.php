<?php

namespace EzHr\Laravel\Auth;

use EzHr\Laravel\Support\Settings;

/**
 * Where the Connector gets its bearer token. An SDK key has one (TokenManager); a partner has its own, and acts as a
 * tenant or as one person through tokens that the partner token asks for (see Partner\Contexts).
 */
interface TokenSource
{
    /** A valid token: cached, or fetched when it is missing or about to end. */
    public function token(): string;

    /** Drops the cached token, so the next call fetches a new one. */
    public function forget(): void;

    /** The settings, after checking that what this kind of token needs is there. @throws \EzHr\Laravel\Exceptions\EzHrException */
    public function validated(): Settings;

    public function userAgent(): string;
}
