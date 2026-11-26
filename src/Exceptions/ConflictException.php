<?php

namespace EzHr\Laravel\Exceptions;

/** 409 or 412: the record changed or is in the wrong state */
class ConflictException extends EzHrException {}
