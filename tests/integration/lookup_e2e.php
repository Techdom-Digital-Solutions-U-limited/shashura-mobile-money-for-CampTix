<?php
// Local sandbox only. Needs the gateway fixtures (see the gateway repo tests/refund_idempotency) and a local WordPress.
$fx = json_decode(file_get_contents(getenv('SHASMOMO_FIXTURE')), true);
define('SHASMOMO_CLIENT_ID', $fx['cid']); define('SHASMOMO_CLIENT_SECRET', $fx['sec']); define('SHASMOMO_WEBHOOK_SECRET', 'whsec_local_test');
define('WP_USE_THEMES', false); define('AUTOMATIC_UPDATER_DISABLED', true); define('DISABLE_WP_CRON', true); define('WP_AUTO_UPDATE_CORE', false);
$_SERVER['HTTP_HOST'] = 'localhost:8000'; $_SERVER['REQUEST_URI'] = '/wordpress/'; $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require getenv('WP_LOAD') ?: 'D:/Xamp/htdocs/wordpress/wp-load.php';
$GW = getenv('GW_LOCAL') ?: 'http://localhost:8000/momo_gateway/api/v1'; $GLOBALS['fail_ref'] = '';
add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( $GW ) {
	if ( 0 !== strpos( $url, 'https://shashura.com/api/v1' ) ) { return $pre; }
	if ( $GLOBALS['fail_ref'] && false !== strpos( $url, $GLOBALS['fail_ref'] ) ) { return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out (simulated)' ); }
	$ch = curl_init( $GW . substr( $url, 27 ) ); $h = array(); foreach ( $args['headers'] as $k => $v ) { $h[] = "$k: $v"; }
	curl_setopt_array( $ch, array( CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $args['method'], CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 60, CURLOPT_HEADER => true ) );
	if ( ! empty( $args['body'] ) ) { curl_setopt( $ch, CURLOPT_POSTFIELDS, $args['body'] ); }
	$raw = curl_exec( $ch ); $code = curl_getinfo( $ch, CURLINFO_HTTP_CODE ); $hs = curl_getinfo( $ch, CURLINFO_HEADER_SIZE ); curl_close( $ch );
	return array( 'headers' => array(), 'body' => substr( $raw, $hs ), 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null );
}, 10, 3 );
add_filter( 'camptix_wp_mail_override', '__return_true' ); add_filter( 'pre_wp_mail', '__return_true' );
global $camptix, $wpdb;
$m = $camptix->get_payment_method_by_id( 'shashura' );
if ( ! $m ) { echo "FATAL: payment method not loaded\n"; exit( 1 ); }
echo 'CampTix lookup contract present: ', ( defined( 'CampTix_Payment_Method::LOOKUP_SETTLED' ) ? 'yes' : 'NO' ), '; feature declared: ', ( $m->supports_feature( 'payment-lookup' ) ? 'yes' : 'NO' ), "\n";
$rp = new ReflectionProperty( $m, 'options' ); $rp->setAccessible( true ); $o = $rp->getValue( $m ); $o['environment'] = 'sandbox'; $rp->setValue( $m, $o );
$ok = true; function chk( $c, $msg ) { global $ok; echo ( $c ? 'PASS ' : 'FAIL ' ) . $msg . "\n"; $ok = $ok && (bool) $c; }
$created = array();
/** A draft order that is due for the timeout sweep. */
function draft_order( $ref, $prices = array( 7500, 7500 ) ) {
	global $created;
	$token = md5( $ref . microtime() ); $total = array_sum( $prices ); $ticket = wp_insert_post( array( 'post_type' => 'tix_ticket', 'post_status' => 'publish', 'post_title' => 'E2E lookup ticket' ) ); $created[] = $ticket;
	$ids = array();
	foreach ( $prices as $i => $price ) {
		$a = wp_insert_post( array( 'post_type' => 'tix_attendee', 'post_status' => 'draft', 'post_title' => "E2E lookup $ref $i" ) ); $created[] = $a;
		$meta = array( 'tix_payment_token' => $token, 'tix_access_token' => $token, 'tix_ticket_id' => $ticket, 'tix_ticket_discounted_price' => $price, 'tix_order_total' => $total,
			'tix_payment_method' => 'shashura', 'tix_receipt_email' => 'b@example.invalid', 'tix_email' => "a$i@example.invalid", 'tix_first_name' => 'E2E', 'tix_last_name' => (string) $i,
			'tix_timestamp' => time() - 7200, 'tix_session_expires_at' => time() - 3600,
			'tix_order' => array( 'items' => array( array( 'id' => $ticket, 'price' => $price, 'quantity' => 1 ) ), 'total' => $total ),
			'_shashura_attempts' => array( array( 'ref' => $ref, 'tid' => '', 'msisdn' => '', 'msisdn_masked' => '2567XXXX', 'name' => 'T', 'network' => 'MTN', 'amount' => $total, 'env' => 'sandbox', 'status' => 'sent', 'created' => time() - 120, 'checked' => 0 ) ) );
		foreach ( $meta as $k => $v ) { update_post_meta( $a, $k, $v ); }
		$ids[] = $a;
	}
	add_post_meta( $ids[0], '_shashura_ref', $ref );
	return array( $token, $ids );
}
function statuses( $ids ) { clean_post_cache( $ids[0] ); return array_map( 'get_post_status', $ids ); }
/** Let the time pass: the kept drafts come due again at a later sweep. */
function later( $ids ) { foreach ( $ids as $id ) { update_post_meta( $id, 'tix_session_expires_at', time() - 3600 ); } }
function sweep() { global $camptix; $camptix->review_timeout_payments(); }

// 1. Paid before the timeout: both tickets of a two-ticket order are published.
list( $t1, $i1 ) = draft_order( 'CTXAAAA00000000PAID' );
sweep();
chk( array( 'publish', 'publish' ) === statuses( $i1 ), 'paid before timeout: whole order completed and kept (' . implode( ',', statuses( $i1 ) ) . ')' );
$tx = get_post_meta( $i1[0], 'tix_transaction_id', true ); chk( '' !== $tx, "transaction recorded ($tx)" );
$before = statuses( $i1 ); sweep(); chk( statuses( $i1 ) === $before, 'a second sweep changes nothing' );

// 2. Pending: reservation kept while the prompt can still be approved.
list( $t2, $i2 ) = draft_order( 'CTXAAAA0000000PEND' );
sweep();
$exp = (int) get_post_meta( $i2[1], 'tix_session_expires_at', true );
chk( array( 'draft', 'draft' ) === statuses( $i2 ) && $exp > time(), 'pending: drafts kept, session expiry pushed to the future on every attendee' );
chk( (int) get_post_meta( $i2[0], 'tix_session_expires_at', true ) === $exp, 'pending: expiry recorded on all attendees of the order' );

// 3. Transport error is not a failed payment.
list( $t3, $i3 ) = draft_order( 'CTXAAAA000000TRANS' ); $GLOBALS['fail_ref'] = 'CTXAAAA000000TRANS';
sweep(); $GLOBALS['fail_ref'] = '';
$kept = (int) get_post_meta( $i3[0], 'tix_session_expires_at', true ); chk( $kept > time() - 5, 'transport error: drafts get a fresh expiry so the next sweep retries' ); later( $i3 );
$att = get_post_meta( $i3[0], '_shashura_attempts', true );
chk( array( 'draft', 'draft' ) === statuses( $i3 ) && 'failed' !== $att[0]['status'] && 'timeout' !== get_post_status( $i3[0] ), 'transport error: order kept, attempt not failed (' . $att[0]['status'] . ')' );
sweep();
chk( array( 'publish', 'publish' ) === statuses( $i3 ), 'transport error: the next sweep finds the payment and settles it' );

// 4. Definitively failed: released.
list( $t4, $i4 ) = draft_order( 'CTXAAAA00000000FAIL' );
sweep();
chk( array( 'timeout', 'timeout' ) === statuses( $i4 ), 'failed payment: the order times out and releases its seats (' . implode( ',', statuses( $i4 ) ) . ')' );

// 5. Amount mismatch: never completed, never released automatically.
list( $t5, $i5 ) = draft_order( 'CTXAAAA0000000MISM' );
sweep();
$att = get_post_meta( $i5[0], '_shashura_attempts', true );
chk( array( 'draft', 'draft' ) === statuses( $i5 ) && 'mismatch' === $att[0]['status'], 'amount mismatch: not completed, held in reconciliation (' . $att[0]['status'] . ')' );

// 6. Webhook/sweep concurrency: the order lock is held, so the sweep waits; then settles once.
list( $t6, $i6 ) = draft_order( 'CTXAAAA000000BUSY0' );
$rm = new ReflectionMethod( $m, 'lock' ); $rm->setAccessible( true ); $lock = $rm->invoke( $m, $t6 );
sweep();
chk( array( 'draft', 'draft' ) === statuses( $i6 ), 'concurrent settlement in progress: the sweep keeps the order' );
$m->unlock( $lock );
later( $i6 );
sweep();
chk( array( 'publish', 'publish' ) === statuses( $i6 ), 'after the lock is released the sweep settles it exactly once' );
$logs = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key='tix_transaction_id'", $i6[0] ) );
chk( 1 == $logs, 'one transaction id recorded' );

// 7. The attempt reference recorded on every draft attendee through update_payment_token_meta().
// (Written when a prompt is sent; exercised here directly through CampTix.)
list( $t7, $i7 ) = draft_order( 'CTXAAAA0000000META' );
$camptix->update_payment_token_meta( $t7, '_shashura_attempt_ref', 'CTXAAAA0000000META' );
chk( 'CTXAAAA0000000META' === get_post_meta( $i7[0], '_shashura_attempt_ref', true ) && 'CTXAAAA0000000META' === get_post_meta( $i7[1], '_shashura_attempt_ref', true ), 'attempt reference is on every draft attendee' );

foreach ( $created as $id ) { wp_delete_post( $id, true ); }
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'shasmomo_lock_%'" );
echo $ok ? "ALL OK\n" : "FAILURES\n";
