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
 * The worker requeues the event without counting the attempt.
 */
final class Lock_Exception extends \RuntimeException {
}
