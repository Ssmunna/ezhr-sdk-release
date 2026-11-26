<?php

namespace EzHr\Laravel\Exceptions;

/** 403 sdk_disabled: Platform Admin has not turned the SDK on for this organization */
class SdkDisabledException extends ForbiddenException {}
