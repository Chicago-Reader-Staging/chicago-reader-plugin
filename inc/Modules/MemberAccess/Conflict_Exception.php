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
 * the event done instead of retrying it. The context carries the Stripe Customer, Stripe
 * Subscription and user, so the Conflicts table on Settings > Member Access can name them.
 */
final class Conflict_Exception extends \Exception {
	/**
	 * Log context: customer_id, subscription_id and user_id, as far as they are known.
	 *
	 * @var array
	 */
	private $context = [];

	/**
	 * Constructor.
	 *
	 * @param string $message Message.
	 * @param array  $context Log context.
	 */
	public function __construct( string $message, array $context = [] ) {
		parent::__construct( $message );
		$this->context = $context;
	}

	/**
	 * Log context.
	 *
	 * @return array
	 */
	public function get_context(): array {
		return $this->context;
	}

	/**
	 * The same conflict, with more context. Values already set are kept.
	 *
	 * @param array $context Log context to add.
	 *
	 * @return Conflict_Exception
	 */
	public function with_context( array $context ): Conflict_Exception {
		return new self( $this->getMessage(), $this->context + $context );
	}
}
