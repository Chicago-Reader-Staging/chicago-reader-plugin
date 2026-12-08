<?php
/**
 * This file will be automatically loaded when the module is active.
 *
 * Member Access: print subscribers pay on a Stripe Payment Link on the print Stripe account,
 * and a $0 Complimentary WooCommerce subscription gives them member access on the site. Stripe
 * decides access and the site follows it. The WooCommerce Stripe gateway that takes donations
 * is never touched.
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
