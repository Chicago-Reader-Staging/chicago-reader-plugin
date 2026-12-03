<?php
/**
 * A case that needs Ja, not a retry.
 *
 * @package ChicagoReader
 */

namespace ChicagoReader\Modules\MemberAccess;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown for conflicts: recorded and reported, never retried.
 */
class Conflict_Exception extends \Exception {}
