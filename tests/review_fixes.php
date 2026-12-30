<?php
// Regressions for the 1.0.8 review feedback: environment-aware refund recovery, the recovery
// capability, payer-only personal data export, and refunds resent only on a proven gateway.
require __DIR__ . '/bootstrap.php';

const TOK = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

function held( $env = 'sandbox', $extra = array() ) {
	$GLOBALS['meta'][1]['tix_payment_token']    = TOK;
	$GLOBALS['meta'][1]['_shashura_refund_hold'] = array_merge( array(
		'op_id'  => 'op_aaaaaaaaaaaaaaaa',
		'phase'  => 'reconciliation_required',
		'at'     => time() - 99999,
		'tid'    => 'mock-tid',
		'env'    => $env,
		'reason' => 'Refund requested.',
		'amount' => null,
	), $extra );
}
function refund_ok( $ref = 'R1' ) {
	return array( 'amount_refunded' => 100.0, 'refunded_total' => 100.0, 'refundable_total' => 0.0, 'fully_refunded' => true, 'refund_ref' => $ref, 'replayed' => false, 'payout' => array( 'status' => 'TS', 'ref' => 'P1', 'message' => '' ) );
}
function not_found() {
	return new WP_Error( 'NOT_FOUND', 404 );
}

// ---- Refund recovery respects the environment the refund was sent in -----------------------
fixture(); $m = method(); held( 'production' );
Shasmomo_API::$statusResponse = not_found(); Shasmomo_API::$statusCalls = [];
$r = $m->reconcile_hold( 1, true );
check( ! $r['ok'] && ! Shasmomo_API::$statusCalls && 0 === Shasmomo_API::$refundCalls, 'a refund sent in production is not looked up (or resent) while the plugin is on sandbox' );
check( false !== strpos( $r['message'], 'production' ) && false !== strpos( $r['message'], 'sandbox' ), 'the message names both environments' );
$r = $m->recover( 1, 'release', '', true );
check( ! $r['ok'] && ! empty( $GLOBALS['meta'][1]['_shashura_refund_hold'] ), 'a hold from another environment cannot be released as "nothing moved"' );
$r = $m->recover( 1, 'check', '', false );
check( ! $r['ok'] && ! Shasmomo_API::$statusCalls, 'the check button is also blocked across environments' );

fixture(); $m = method(); held( 'sandbox' );
$r = $m->recover( 1, 'release', '', true );
check( $r['ok'] && empty( $GLOBALS['meta'][1]['_shashura_refund_hold'] ), 'a same-environment hold with no reversal reference can still be released after checking' );

// ---- Recovery capability --------------------------------------------------------------------
fixture(); $m = method();
$GLOBALS['multisite'] = true;
check( 'manage_sites' === invoke( $m, 'recovery_capability' ), 'on multisite the recovery box needs manage_sites, like CampTix attendee status changes' );
$GLOBALS['multisite'] = false;
check( 'manage_options' === invoke( $m, 'recovery_capability' ), 'a single site, which has no manage_sites, falls back to manage_options' );

$_POST = array( 'attendee_id' => '1', 'recovery' => 'complete', 'refund_ref' => 'R1', 'confirmed' => '1' );
$GLOBALS['multisite'] = true; $GLOBALS['user_caps'] = array( 'manage_options', 'manage_attendees' ); // an organizer
if ( ! function_exists( 'check_admin_referer' ) ) { function check_admin_referer( $a ) { return true; } }
held( 'sandbox' );
$blocked = false;
try { $m->handle_recovery(); } catch ( WpDied $e ) { $blocked = true; }
check( $blocked && ! empty( $GLOBALS['meta'][1]['_shashura_refund_hold'] ) && ! $GLOBALS['camptix']->reports, 'an organizer without manage_sites cannot mark tickets refunded' );

// ---- Personal data export: payer data goes to the payer only ---------------------------------
fixture(); $m = method();
$GLOBALS['meta'][1]['tix_receipt_email'] = 'payer@example.test';
$GLOBALS['meta'][2] = $GLOBALS['meta'][1];
$GLOBALS['order_ids'] = [ 2 ];
$names = function ( $export ) { return array_column( $export['data'][0]['data'], 'name' ); };
$other = $m->privacy_export( 'guest@example.test' );
check( $other['data'] && ! in_array( 'Mobile number', $names( $other ), true ) && ! in_array( 'Registered name', $names( $other ), true ), 'another attendee on the order does not receive the payer\'s number or name' );
check( in_array( 'Reference', $names( $other ), true ) && in_array( 'Status', $names( $other ), true ), 'the other attendee still gets the payment reference and status' );
$payer = $m->privacy_export( 'Payer@Example.test' );
check( in_array( 'Mobile number', $names( $payer ), true ) && in_array( 'Registered name', $names( $payer ), true ), 'the payer (matched case-insensitively on the receipt email) receives their own number and name' );
unset( $GLOBALS['meta'][2]['tix_receipt_email'] );
$unknown = $m->privacy_export( 'payer@example.test' );
check( ! in_array( 'Mobile number', $names( $unknown ), true ), 'with no receipt email recorded, the number and name are withheld' );

// ---- Automatic resend needs proof that the gateway honours the key -----------------------------
fixture(); $m = method();
Shasmomo_API::$refundResponse = refund_ok(); Shasmomo_API::$statusResponse = not_found(); Shasmomo_API::$statusCalls = [];
$m->send_refund_request( TOK );
check( ! array_key_exists( 'shasmomo_idem_proof', $GLOBALS['options'] ), 'a gateway that cannot find a refund by our key is not treated as honouring it' );

fixture(); $m = method();
Shasmomo_API::$refundResponse = refund_ok( 'R1' ); Shasmomo_API::$statusResponse = refund_ok( 'R1' ); Shasmomo_API::$statusCalls = [];
$m->send_refund_request( TOK );
check( md5( '|sandbox' ) === ( $GLOBALS['options']['shasmomo_idem_proof'] ?? null ) && 1 === count( Shasmomo_API::$statusCalls ), 'a refund found again by its key proves the gateway honours it (one extra lookup)' );
$m->send_refund_request( TOK );
check( 1 === count( Shasmomo_API::$statusCalls ), 'the proof is looked up only once' );

fixture(); $m = method(); held( 'sandbox' );
Shasmomo_API::$statusResponse = not_found(); Shasmomo_API::$refundResponse = refund_ok();
$r = $m->reconcile_hold( 1, true );
check( $r['ok'] && 0 === Shasmomo_API::$refundCalls && false !== strpos( $r['message'], 'not sent again' ), 'the automatic replay is not sent on an unproven gateway' );
$GLOBALS['options']['shasmomo_idem_proof'] = md5( '|sandbox' );
$r = $m->reconcile_hold( 1, true );
check( 1 === Shasmomo_API::$refundCalls, 'the same replay is sent once the gateway has been proven' );
$GLOBALS['options']['shasmomo_idem_proof'] = md5( '|production' );
fixture(); $m = method(); held( 'sandbox' ); $GLOBALS['options']['shasmomo_idem_proof'] = md5( '|production' );
Shasmomo_API::$statusResponse = not_found();
$m->reconcile_hold( 1, true );
check( 0 === Shasmomo_API::$refundCalls, 'a proof earned in another environment does not count' );
