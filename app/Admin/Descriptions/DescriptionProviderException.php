<?php

namespace App\Admin\Descriptions;

/** Contains only a safe local message, never upstream bodies, request headers or credentials. */
class DescriptionProviderException extends \RuntimeException {}
