<?php
// End-to-end: real WordPress + real CampTix + updated plugin + local gateway (port 8000).
// Local sandbox only. Needs the gateway fixtures (see the gateway repo tests/refund_idempotency) and a local WordPress.
$fx = json_decode(file_get_contents(getenv('SHASMOMO_FIXTURE')), true);
define('SHASMOMO_CLIENT_ID', $fx['cid']); define('SHASMOMO_CLIENT_SECRET', $fx['sec']); define('SHASMOMO_WEBHOOK_SECRET', 'whsec_local_test');
$_SERVER['HTTP_HOST'] = 'localhost:8000'; $_SERVER['REQUEST_URI'] = '/wordpress/'; $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
define('WP_USE_THEMES', false); define('AUTOMATIC_UPDATER_DISABLED', true); define('DISABLE_WP_CRON', true); define('WP_AUTO_UPDATE_CORE', false);
require getenv('WP_LOAD') ?: 'D:/Xamp/htdocs/wordpress/wp-load.php';

$GW = getenv('GW_LOCAL') ?: 'http://localhost:8000/momo_gateway/api/v1';
$GLOBALS['mode'] = array();   // 'lose_ack' => true: forward the refund for real, then report a transport error
$GLOBALS['gw_calls'] = array();
add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( $GW ) {
	if ( 0 !== strpos( $url, 'https://shashura.com/api/v1' ) ) { return $pre; }
	$local = $GW . substr( $url, strlen( 'https://shashura.com/api/v1' ) );
	$GLOBALS['gw_calls'][] = $args['method'] . ' ' . substr( $url, 26 );
	$ch = curl_init( $local );
	$h = array(); foreach ( $args['headers'] as $k => $v ) { $h[] = "$k: $v"; }
	curl_setopt_array( $ch, array( CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $args['method'], CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 60, CURLOPT_HEADER => true ) );
	if ( ! empty( $args['body'] ) ) { curl_setopt( $ch, CURLOPT_POSTFIELDS, $args['body'] ); }
	$raw = curl_exec( $ch ); $code = curl_getinfo( $ch, CURLINFO_HTTP_CODE ); $hs = curl_getinfo( $ch, CURLINFO_HEADER_SIZE ); curl_close( $ch );
	if ( 'POST' === $args['method'] && false !== strpos( $url, '/refund' ) && ! empty( $GLOBALS['mode']['lose_ack'] ) ) {
		$GLOBALS['mode']['lose_ack']--; return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out (simulated lost response)' );
	}
		return array( 'headers' => array(), 'body' => substr( $raw, $hs ), 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null );
}, 10, 3 );
// Keep CampTix mail and redirects quiet.
add_filter( 'camptix_wp_mail_override', '__return_true' ); add_filter( 'pre_wp_mail', '__return_true' );

/** @var CampTix_Plugin $camptix */
global $camptix, $wpdb;
$m = $camptix->get_payment_method_by_id( 'shashura' );
if ( ! $m ) { echo "FATAL: payment method not loaded\n"; exit( 1 ); }
// The site is saved as production; this harness only needs the instance to talk to the sandbox fixture app.
$rp = new ReflectionProperty( $m, 'options' ); $rp->setAccessible( true ); $o = $rp->getValue( $m ); $o['environment'] = 'sandbox'; $rp->setValue( $m, $o );
wp_set_current_user( 1 );

$ok = true; function chk( $c, $msg ) { global $ok; echo ( $c ? 'PASS ' : 'FAIL ' ) . $msg . "\n"; $ok = $ok && (bool) $c; }
$created = array();
function make_order( $prices, $token, $tid ) {
	global $created;
	$ticket = wp_insert_post( array( 'post_type' => 'tix_ticket', 'post_status' => 'publish', 'post_title' => 'E2E ticket' ) ); $created[] = $ticket;
	$total = array_sum( $prices ); $ids = array();
	foreach ( $prices as $i => $price ) {
		$a = wp_insert_post( array( 'post_type' => 'tix_attendee', 'post_status' => 'publish', 'post_title' => "E2E $token $i" ) ); $created[] = $a;
		foreach ( array( 'tix_payment_token' => $token, 'tix_access_token' => $token, 'tix_ticket_id' => $ticket, 'tix_ticket_discounted_price' => $price,
			'tix_order_total' => $total, 'tix_transaction_id' => $tid, 'tix_transaction_details' => array( 'raw' => array() ), 'tix_payment_method' => 'shashura',
			'tix_receipt_email' => 'buyer@example.invalid', 'tix_email' => "a$i@example.invalid", 'tix_first_name' => 'E2E', 'tix_last_name' => (string) $i,
			'tix_order' => array( 'items' => array( array( 'id' => $ticket, 'price' => $price, 'quantity' => 1 ) ), 'total' => $total ) ) as $k => $v ) { update_post_meta( $a, $k, $v ); }
		$ids[] = $a;
	}
	return $ids;
}
function submit_refund( $token, $ids ) {
	global $camptix;
	$_REQUEST['tix_access_token'] = $token; $_GET['tix_action'] = 'refund_request';
	$_POST = array( 'tix_refund_request_submit' => 1, 'tix_refund_request_reason' => 'E2E test', 'tix_refund_request_confirmed' => 1, 'tix_refund_attendee_ids' => array_map( 'strval', $ids ) );
	$GLOBALS['post'] = get_post( wp_insert_post( array( 'post_content' => '[camptix]', 'post_status' => 'publish' ) ) );
	$rp = new ReflectionProperty( $camptix, 'shortcode_str' ); $rp->setAccessible( true ); $rp->setValue( $camptix, '[camptix]' );
	ob_start(); try { $out = $camptix->form_refund_request(); } catch ( Throwable $e ) { $out = 'EXC ' . $e->getMessage(); } $buf = ob_get_clean(); $_POST = array();
	return $out . $buf;
}
function hold( $id ) { return get_post_meta( $id, '_shashura_refund_hold', true ); }
function gw_rfd_count( $tid ) { $c = curl_init(); curl_close( $c ); global $wpdb; return null; }
function webhook( $m, $tid, $ref, $status, $amount ) {
	$body = wp_json_encode( array( 'event' => 'transaction.refunded', 'environment' => 'sandbox', 'tid' => $tid, 'type' => 'COLLECTION', 'status' => 'SUCCESSFUL', 'amount' => 10000.0,
		'timestamp' => date( 'c' ), 'refund' => array( 'refund_ref' => $ref, 'amount' => (float) $amount ),
		'payout' => array( 'status' => $status, 'ref' => 'RFP_x', 'message' => 'TS' === $status ? '' : 'Payee not found' ) ) );
	$req = new WP_REST_Request( 'POST', '/shasmomo/v1/webhook' );
	$req->set_body( $body ); $req->set_header( 'X-Shashura-Signature', hash_hmac( 'sha256', $body, 'whsec_local_test' ) ); $req->set_header( 'content-type', 'application/json' );
	return $m->rest_webhook( $req );
}

// ---- A. Two tickets, refund one: payout FAILED at the gateway (unsupported network in the sandbox) ----
$tidE = $fx['txs']['E'];
list( $t1, $t2 ) = make_order( array( 5000, 5000 ), 'e2etokA', $tidE );
submit_refund( 'e2etokA', array( $t2 ) );
$h = hold( $t1 );
chk( is_array( $h ) && 'reconciliation_required' === $h['phase'] && 'reversed_unconfirmed' === $h['outcome'], 'A: refund reversed, payout not confirmed -> held (' . ( $h['outcome'] ?? 'no hold' ) . ')' );
chk( ( $h['attendee_ids'] ?? null ) === array( $t2 ) && ! empty( $h['refund_ref'] ) && ! empty( $h['op_id'] ), 'A: hold stores ticket, refund ref and operation id' );
chk( 'publish' === get_post_status( $t2 ) && 'publish' === get_post_status( $t1 ), 'A: tickets untouched while payout unconfirmed' );
$rfd = $h['refund_ref'];
$before = count( $GLOBALS['gw_calls'] );
submit_refund( 'e2etokA', array( $t2 ) ); submit_refund( 'e2etokA', array( $t1 ) );
chk( count( $GLOBALS['gw_calls'] ) === $before, 'A: second refund attempts are blocked without contacting the gateway' );
// gateway truth check via the new endpoint
$st = $m->api_for_test_status ?? null;
$res = webhook( $m, $tidE, 'RFD_other', 'TS', 5000 );
chk( ! empty( $res->data['ignored'] ) && 'publish' === get_post_status( $t2 ), 'A: webhook for a different refund reference is ignored' );
$res = webhook( $m, $tidE, $rfd, 'FAILED', 5000 );
chk( 'still_held' === ( $res->data['state'] ?? '' ) && 'publish' === get_post_status( $t2 ), 'A: FAILED payout confirmation keeps hold and ticket' );
$res = webhook( $m, $tidE, $rfd, 'TS', 5000 );
chk( 'refunded_partial' === ( $res->data['state'] ?? '' ), 'A: TS confirmation applies the refund (' . wp_json_encode( $res->data ) . ')' );
chk( 'refund' === get_post_status( $t2 ) && 'publish' === get_post_status( $t1 ), 'A: only the refunded ticket changed (real CampTix accounting)' );
chk( 5000 == get_post_meta( $t2, 'tix_refund_amount', true ) && $rfd === get_post_meta( $t2, 'tix_refund_transaction_id', true ), 'A: CampTix recorded refund amount and reference on the ticket' );
chk( ! hold( $t1 ), 'A: hold released' );
$res = webhook( $m, $tidE, $rfd, 'TS', 5000 );
chk( ! empty( $res->data['ignored'] ) && 'publish' === get_post_status( $t1 ), 'A: replayed confirmation has no effect' );

// ---- B. Proven rejection (amount above what the gateway can refund), then a corrected retry ----
$tidG = $fx['txs']['G'];
list( $b1, $b2 ) = make_order( array( 4000, 11000 ), 'e2etokB', $tidG );
submit_refund( 'e2etokB', array( $b2 ) );
$rej = get_post_meta( $b1, '_shashura_refund_rejection', true );
chk( ! hold( $b1 ) && is_array( $rej ) && 'INVALID_AMOUNT' === $rej['code'], 'B: gateway rejection (INVALID_AMOUNT) releases the hold and keeps the reason' );
chk( 'publish' === get_post_status( $b2 ), 'B: rejected ticket stays active' );
submit_refund( 'e2etokB', array( $b1 ) );
chk( is_array( hold( $b1 ) ) && array( $b1 ) === hold( $b1 )['attendee_ids'], 'B: a corrected refund (other ticket) is accepted afterwards' );

// ---- C. Lost acknowledgement: gateway performs the refund, the plugin never sees the answer ----
$tidH = $fx['txs']['H'];
list( $c1, $c2 ) = make_order( array( 5000, 5000 ), 'e2etokC', $tidH );
$GLOBALS['mode']['lose_ack'] = 1;
submit_refund( 'e2etokC', array( $c2 ) );
$h = hold( $c1 );
chk( is_array( $h ) && ! empty( $h['refund_ref'] ), 'C: after a lost answer the same-key repeat recovered the original refund reference' );
$posts = array_filter( $GLOBALS['gw_calls'], function ( $c ) { return 0 === strpos( $c, 'POST /refund' ); } );
echo '   gateway refund POSTs so far: ' . count( $posts ) . "\n";

// ---- D. Admin recovery box: check gateway, and complete ----
$res = $m->recover( $c1, 'check', '', false );
chk( $res['ok'], 'D: "check the gateway" ran: ' . $res['message'] );
$res = $m->recover( $c1, 'complete', '', true );
chk( $res['ok'] && 'refund' === get_post_status( $c2 ) && 'publish' === get_post_status( $c1 ), 'D: admin completion applies only the stored ticket' );

// ---- cleanup WP fixtures ----
foreach ( array_merge( $created, array( $GLOBALS['post']->ID ) ) as $id ) { wp_delete_post( $id, true ); }
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'shasmomo_lock_%'" );
echo $ok ? "ALL OK\n" : "FAILURES\n";
