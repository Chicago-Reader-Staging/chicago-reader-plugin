<?php
/**
 * Member Access conflict.
 *
 * @package ChicagoReader
 */

namespace ChicagoReader\Modules\MemberAccess;

defined( 'ABSPATH' ) || exit;

/**
 * A case a person has to resolve, such as a checkout email that belongs to an editor's account.
 *
 * Retrying cannot fix a conflict, so the worker records it, emails the alert address and marks
 * the event done instead of retrying it.
 */
final class Conflict_Exception extends \Exception {
}
