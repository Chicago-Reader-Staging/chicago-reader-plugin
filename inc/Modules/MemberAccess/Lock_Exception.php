<?php
/**
 * Member Access lock contention.
 *
 * @package ChicagoReader
 */

namespace ChicagoReader\Modules\MemberAccess;

defined( 'ABSPATH' ) || exit;

/**
 * Another job holds the lock for this Stripe Customer.
 *
 * The events of one checkout arrive together, so this is the normal case, not a failure: the
 * worker puts the event back in the queue without counting the attempt.
 */
final class Lock_Exception extends \RuntimeException {
}
