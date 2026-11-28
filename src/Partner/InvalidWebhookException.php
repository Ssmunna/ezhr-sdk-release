<?php

namespace EzHr\Laravel\Partner;

use EzHr\Laravel\Exceptions\EzHrException;

/** A webhook that is not genuine: no signature, a wrong one, a replay, or not an EZ HR event. Answer 400 or 401 and do nothing. */
class InvalidWebhookException extends EzHrException {}
