<?php
/**
 * This file will be automatically loaded when the module is active.
 *
 * Member Access: Stripe print subscriptions grant a $0 Complimentary site subscription.
 *
 * @package ChicagoReader
 */

namespace ChicagoReader\Modules\MemberAccess;

defined( 'ABSPATH' ) || exit;

Store::init();
Webhook::init();
Worker::init();
Reconciler::init();
Admin_Page::init();
Settings_Route::init();
Staging_Guard::init();
