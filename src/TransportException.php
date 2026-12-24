<?php
declare(strict_types=1);

namespace Drengi\Sdk;

/** No usable API response. A write may already have succeeded. */
final class TransportException extends \RuntimeException {}
