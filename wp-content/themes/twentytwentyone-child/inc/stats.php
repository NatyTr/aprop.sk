<?php
/**
 * Admin prehľad: predaj, newsletter, formuláre za posledných 10 dní.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function aprop_stats_since() {
	$start = new DateTime( 'now', wp_timezone() );
	$start->setTime( 0, 0, 0 );
	$start->modify( '-9 days' );
	return $start->format( 'Y-m-d H:i:s' );
}

function aprop_stats_excluded_emails() {
	return array(
		'n.truchlikova@gmail.com',
	);
}

function aprop_stats_is_excluded_email( $email ) {
	return in_array( strtolower( trim( (string) $email ) ), aprop_stats_excluded_emails(), true );
}

function aprop_stats_install() {
	if ( get_option( 'aprop_stats_db_version' ) === '1' ) {
		return;
	}

	global $wpdb;

	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	$table   = $wpdb->prefix . 'aprop_stats_log';
	$charset = $wpdb->get_charset_collate();

	$sql = "CREATE TABLE {$table} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		created_at datetime NOT NULL,
		event_type varchar(20) NOT NULL,
		status varchar(20) NOT NULL,
		source varchar(40) NOT NULL,
		label varchar(190) NOT NULL,
		email varchar(190) NOT NULL DEFAULT '',
		detail varchar(255) NOT NULL DEFAULT '',
		ref varchar(64) NOT NULL DEFAULT '',
		PRIMARY KEY  (id),
		UNIQUE KEY ref (ref),
		KEY created_at (created_at)
	) {$charset};";

	dbDelta( $sql );
	update_option( 'aprop_stats_db_version', '1', false );
}

function aprop_stats_log( $row ) {
	aprop_stats_install();

	global $wpdb;

	$ref = isset( $row['ref'] ) ? sanitize_text_field( $row['ref'] ) : '';
	if ( $ref === '' ) {
		$ref = 'evt-' . wp_generate_password( 16, false, false );
	}

	$exists = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT id FROM {$wpdb->prefix}aprop_stats_log WHERE ref = %s",
			$ref
		)
	);
	if ( $exists ) {
		return;
	}

	$wpdb->insert(
		$wpdb->prefix . 'aprop_stats_log',
		array(
			'created_at' => isset( $row['created_at'] ) ? $row['created_at'] : current_time( 'mysql' ),
			'event_type' => sanitize_key( $row['event_type'] ),
			'status'     => sanitize_key( $row['status'] ),
			'source'     => sanitize_key( $row['source'] ),
			'label'      => sanitize_text_field( $row['label'] ),
			'email'      => sanitize_email( isset( $row['email'] ) ? $row['email'] : '' ),
			'detail'     => sanitize_text_field( isset( $row['detail'] ) ? $row['detail'] : '' ),
			'ref'        => $ref,
		)
	);
}

function aprop_stats_log_newsletter( $args ) {
	$status = isset( $args['status'] ) ? $args['status'] : '';
	if ( $status !== 'ok' && $status !== 'error' ) {
		return;
	}

	$source = isset( $args['source'] ) ? $args['source'] : 'web';
	aprop_stats_log(
		array(
			'event_type' => 'newsletter',
			'status'     => $args['status'],
			'source'     => $source,
			'label'      => $source === 'checkout' ? 'Newsletter pri objednávke' : 'Newsletter z pätičky',
			'email'      => isset( $args['email'] ) ? $args['email'] : '',
			'detail'     => isset( $args['detail'] ) ? $args['detail'] : '',
			'ref'        => isset( $args['ref'] ) ? $args['ref'] : '',
			'created_at' => isset( $args['created_at'] ) ? $args['created_at'] : null,
		)
	);
}

function aprop_stats_import_checkout_notes() {
	global $wpdb;

	$notes = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT comment_ID, comment_post_ID, comment_date, comment_content
			FROM {$wpdb->comments}
			WHERE comment_type = 'order_note'
			AND comment_date >= %s
			AND comment_content LIKE %s
			ORDER BY comment_ID DESC",
			aprop_stats_since(),
			$wpdb->esc_like( 'Ecomail:' ) . '%'
		)
	);

	foreach ( $notes as $note ) {
		$email  = '';
		$order  = function_exists( 'wc_get_order' ) ? wc_get_order( $note->comment_post_ID ) : null;
		if ( $order ) {
			$email = $order->get_billing_email();
		}

		if ( false !== strpos( $note->comment_content, 'zlyhalo' ) ) {
			continue;
		}

		aprop_stats_log_newsletter(
			array(
				'status'     => 'ok',
				'source'     => 'checkout',
				'email'      => $email,
				'ref'        => 'order-' . (int) $note->comment_post_ID,
				'created_at' => $note->comment_date,
			)
		);
	}
}

function aprop_stats_import_failed_checkout_notes() {
	global $wpdb;

	$notes = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT comment_post_ID, comment_date, comment_content
			FROM {$wpdb->comments}
			WHERE comment_type = 'order_note'
			AND comment_content LIKE %s
			ORDER BY comment_ID DESC",
			$wpdb->esc_like( 'Ecomail:' ) . '%' . $wpdb->esc_like( 'zlyhalo' ) . '%'
		)
	);

	foreach ( $notes as $note ) {
		$email = '';
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $note->comment_post_ID ) : null;
		if ( $order ) {
			$email = $order->get_billing_email();
		}

		aprop_stats_log_newsletter(
			array(
				'status'     => 'error',
				'source'     => 'checkout',
				'email'      => $email,
				'detail'     => wp_strip_all_tags( $note->comment_content ),
				'ref'        => 'order-' . (int) $note->comment_post_ID,
				'created_at' => $note->comment_date,
			)
		);
	}
}

function aprop_stats_form_label_from_subject( $subject ) {
	$subject = wp_specialchars_decode( (string) $subject );

	if ( preg_match( '/odst[uú]penie od zmluvy/iu', $subject ) ) {
		return 'Odstúpenie od zmluvy';
	}
	if ( preg_match( '/dopyt od/iu', $subject ) ) {
		return 'Záujem o kurzy';
	}

	$name = wp_specialchars_decode( get_bloginfo( 'name' ) );
	if ( $name !== '' && stripos( $subject, $name ) === 0 && false !== strpos( $subject, '"' ) ) {
		return 'Kontaktný formulár';
	}

	return '';
}

function aprop_stats_email_from_text( $text ) {
	$shop = array_merge( array( 'info@aprop.sk' ), aprop_stats_excluded_emails() );
	$admin = strtolower( (string) get_option( 'admin_email' ) );
	if ( $admin !== '' && ! in_array( $admin, $shop, true ) ) {
		$shop[] = $admin;
	}
	if ( ! preg_match_all( '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', (string) $text, $found ) ) {
		return '';
	}
	foreach ( $found[0] as $email ) {
		if ( ! in_array( strtolower( $email ), $shop, true ) ) {
			return sanitize_email( $email );
		}
	}
	return sanitize_email( $found[0][0] );
}

function aprop_stats_name_from_text( $text ) {
	if ( ! preg_match( '/Od:\s*(.+)/u', wp_strip_all_tags( (string) $text ), $match ) ) {
		return '';
	}
	$name = trim( preg_replace( '/\b[\w.+-]+@[\w.-]+\.[A-Za-z]{2,}\b/', '', $match[1] ) );
	return sanitize_text_field( $name );
}

function aprop_stats_forms() {
	global $wpdb;

	$items = array();
	$since = aprop_stats_since();
	$table = $wpdb->prefix . 'wpml_mails';
	$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );

	if ( $found ) {
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT mail_id, timestamp, subject, message, error
				FROM {$table}
				WHERE timestamp >= %s
				ORDER BY timestamp DESC
				LIMIT 300",
				$since
			)
		);
		foreach ( $rows as $row ) {
			$label = aprop_stats_form_label_from_subject( $row->subject );
			if ( $label === '' ) {
				continue;
			}
			$email = aprop_stats_email_from_text( $row->message );
			$key   = $email !== '' ? $label . '|' . strtolower( $email ) . '|' . substr( $row->timestamp, 0, 16 ) : 'mail-' . $row->mail_id;
			$items[ $key ] = array(
				'time'   => $row->timestamp,
				'label'  => $label,
				'email'  => $email,
				'name'   => aprop_stats_name_from_text( $row->message ),
				'status' => $row->error ? 'error' : 'ok',
				'detail' => $row->error ? sanitize_text_field( $row->error ) : '',
			);
		}
	}

	$logged = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT id, created_at, status, label, email, detail
			FROM {$wpdb->prefix}aprop_stats_log
			WHERE event_type = 'form' AND created_at >= %s
			ORDER BY created_at DESC",
			$since
		)
	);
	foreach ( $logged as $row ) {
		$key = $row->email !== '' ? $row->label . '|' . strtolower( $row->email ) . '|' . substr( $row->created_at, 0, 16 ) : 'log-' . $row->id;
		if ( isset( $items[ $key ] ) ) {
			continue;
		}
		$items[ $key ] = array(
			'time'   => $row->created_at,
			'label'  => $row->label,
			'email'  => $row->email,
			'name'   => $row->detail,
			'status' => $row->status,
			'detail' => $row->status === 'error' ? $row->detail : '',
		);
	}

	usort(
		$items,
		function ( $a, $b ) {
			return strcmp( $b['time'], $a['time'] );
		}
	);

	$items = array_values(
		array_filter(
			$items,
			function ( $item ) {
				return ! aprop_stats_is_excluded_email( $item['email'] );
			}
		)
	);

	return $items;
}

function aprop_stats_money( $amount ) {
	if ( function_exists( 'wc_price' ) ) {
		return wc_price( $amount );
	}
	return esc_html( number_format( (float) $amount, 2, ',', ' ' ) . ' €' );
}

function aprop_stats_shop_orders( $since = '' ) {
	if ( ! function_exists( 'wc_get_orders' ) ) {
		return array();
	}

	$args = array(
		'limit'    => -1,
		'type'     => 'shop_order',
		'status'   => array( 'pending', 'processing', 'on-hold', 'completed' ),
		'orderby'  => 'date',
		'order'    => 'DESC',
		'return'   => 'objects',
	);

	if ( $since !== '' ) {
		$start = new DateTime( $since, wp_timezone() );
		$args['date_created'] = $start->getTimestamp() . '...' . time();
	}

	$orders = wc_get_orders( $args );
	return is_array( $orders ) ? $orders : array();
}

function aprop_stats_orders() {
	$shop_orders = aprop_stats_shop_orders( aprop_stats_since() );
	$recent      = array();

	foreach ( array_slice( $shop_orders, 0, 8 ) as $order ) {
		$created = $order->get_date_created();
		$row = new stdClass();
		$row->order_id     = $order->get_id();
		$row->date_created = $created ? $created->date( 'Y-m-d H:i:s' ) : '';
		$row->total_sales  = $order->get_total();
		$recent[] = $row;
	}

	return array(
		'count'  => count( $shop_orders ),
		'recent' => $recent,
		'all'    => $shop_orders,
	);
}

function aprop_stats_day_label( $date ) {
	$today     = wp_date( 'Y-m-d' );
	$yesterday = wp_date( 'Y-m-d', time() - DAY_IN_SECONDS );
	if ( $date === $today ) {
		return 'Dnes';
	}
	if ( $date === $yesterday ) {
		return 'Včera';
	}

	$day = DateTime::createFromFormat( 'Y-m-d', $date, wp_timezone() );
	if ( ! $day ) {
		return $date;
	}

	$label = wp_date( 'l j. n.', $day->getTimestamp() );
	return mb_strtoupper( mb_substr( $label, 0, 1 ) ) . mb_substr( $label, 1 );
}

function aprop_stats_daily( $forms, $newsletter_rows, $shop_orders = array() ) {
	$tz    = wp_timezone();
	$start = new DateTime( aprop_stats_since(), $tz );
	$end   = new DateTime( 'now', $tz );
	$end->setTime( 0, 0, 0 );
	$days = array();

	for ( $cursor = clone $start; $cursor <= $end; $cursor->modify( '+1 day' ) ) {
		$key           = $cursor->format( 'Y-m-d' );
		$days[ $key ] = array(
			'label'      => aprop_stats_day_label( $key ),
			'orders'     => 0,
			'newsletter' => 0,
			'forms'      => 0,
			'today'      => $key === $end->format( 'Y-m-d' ),
		);
	}

	foreach ( $shop_orders as $order ) {
		$created = $order->get_date_created();
		if ( ! $created ) {
			continue;
		}
		$key = wp_date( 'Y-m-d', $created->getTimestamp() );
		if ( isset( $days[ $key ] ) ) {
			$days[ $key ]['orders']++;
		}
	}

	foreach ( $newsletter_rows as $row ) {
		if ( $row->status !== 'ok' ) {
			continue;
		}
		$key = substr( $row->created_at, 0, 10 );
		if ( isset( $days[ $key ] ) ) {
			$days[ $key ]['newsletter']++;
		}
	}

	foreach ( $forms as $row ) {
		if ( $row['status'] !== 'ok' ) {
			continue;
		}
		$key = substr( $row['time'], 0, 10 );
		if ( isset( $days[ $key ] ) ) {
			$days[ $key ]['forms']++;
		}
	}

	return array_reverse( $days, true );
}

function aprop_stats_newsletter() {
	global $wpdb;

	aprop_stats_import_checkout_notes();

	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT created_at, status, label, email, detail
			FROM {$wpdb->prefix}aprop_stats_log
			WHERE event_type = 'newsletter' AND status = 'ok' AND created_at >= %s
			ORDER BY created_at DESC",
			aprop_stats_since()
		)
	);

	$ok = 0;
	$error = 0;
	$visible = array();
	foreach ( $rows as $row ) {
		if ( aprop_stats_is_excluded_email( $row->email ) ) {
			continue;
		}
		$visible[] = $row;
		if ( $row->status === 'ok' ) {
			$ok++;
		} else {
			$error++;
		}
	}

	return array(
		'ok'    => $ok,
		'error' => $error,
		'rows'  => $visible,
	);
}

function aprop_stats_failed_newsletters() {
	global $wpdb;

	aprop_stats_import_failed_checkout_notes();

	$rows = $wpdb->get_results(
		"SELECT created_at, label, email, detail
		FROM {$wpdb->prefix}aprop_stats_log
		WHERE event_type = 'newsletter' AND status = 'error'
		ORDER BY created_at DESC"
	);

	if ( ! is_array( $rows ) ) {
		return array();
	}

	return array_values(
		array_filter(
			$rows,
			function ( $row ) {
				return ! aprop_stats_is_excluded_email( $row->email );
			}
		)
	);
}

function aprop_stats_ecomail_health() {
	$cached = get_transient( 'aprop_ecomail_health_v2' );
	if ( is_array( $cached ) ) {
		return $cached;
	}

	$api_key = defined( 'APROP_ECOMAIL_API_KEY' ) ? APROP_ECOMAIL_API_KEY : '';
	$list_id = defined( 'APROP_ECOMAIL_LIST_ID' ) ? (int) APROP_ECOMAIL_LIST_ID : 0;

	if ( $api_key === '' || $list_id < 1 ) {
		$result = array(
			'ok'      => false,
			'message' => 'Ecomail nie je nastavený.',
		);
		set_transient( 'aprop_ecomail_health_v2', $result, 2 * MINUTE_IN_SECONDS );
		return $result;
	}

	$response = wp_remote_get(
		'https://api2.ecomailapp.cz/lists/' . $list_id,
		array(
			'timeout' => 6,
			'headers' => array(
				'key' => $api_key,
			),
		)
	);

	if ( is_wp_error( $response ) ) {
		$result = array(
			'ok'      => false,
			'message' => 'Ecomail je odpojený.',
		);
	} else {
		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		$list = is_array( $body ) && isset( $body['list'] ) && is_array( $body['list'] ) ? $body['list'] : array();
		$returned_id = isset( $list['id'] ) ? (int) $list['id'] : 0;
		$name = isset( $list['name'] ) ? sanitize_text_field( $list['name'] ) : '';

		if ( $code >= 200 && $code < 300 && $returned_id === $list_id ) {
			$result = array(
				'ok'      => true,
				'message' => 'Ecomail je pripojený na zoznam ' . ( $name !== '' ? $name : 'ID ' . $list_id ) . ' (ID ' . $list_id . ')',
			);
		} elseif ( $code >= 200 && $code < 300 ) {
			$result = array(
				'ok'      => false,
				'message' => 'Ecomail je odpojený. Zoznam ID ' . $list_id . ' sa nenašiel.',
			);
		} else {
			$result = array(
				'ok'      => false,
				'message' => 'Ecomail je odpojený.',
			);
		}
	}

	set_transient( 'aprop_ecomail_health_v2', $result, ! empty( $result['ok'] ) ? 15 * MINUTE_IN_SECONDS : 2 * MINUTE_IN_SECONDS );
	return $result;
}

function aprop_stats_posted_value( $posted, $key ) {
	if ( empty( $posted[ $key ] ) ) {
		return '';
	}
	$value = $posted[ $key ];
	if ( is_array( $value ) ) {
		$value = reset( $value );
	}
	return is_string( $value ) ? $value : '';
}

function aprop_stats_on_cf7( $contact_form, $status ) {
	if ( ! is_object( $contact_form ) || ! method_exists( $contact_form, 'title' ) ) {
		return;
	}

	$email = '';
	$name  = '';
	if ( class_exists( 'WPCF7_Submission' ) ) {
		$submission = WPCF7_Submission::get_instance();
		if ( $submission ) {
			$posted = $submission->get_posted_data();
			foreach ( array( 'your-email', 'email' ) as $key ) {
				$candidate = aprop_stats_posted_value( $posted, $key );
				if ( is_email( $candidate ) ) {
					$email = $candidate;
					break;
				}
			}
			$operator = aprop_stats_posted_value( $posted, 'operator-name' );
			if ( $operator !== '' ) {
				$name = $operator;
			} else {
				$name = trim( aprop_stats_posted_value( $posted, 'your-name' ) . ' ' . aprop_stats_posted_value( $posted, 'your-surname' ) );
			}
		}
	}

	aprop_stats_log(
		array(
			'event_type' => 'form',
			'status'     => $status,
			'source'     => 'cf7',
			'label'      => $contact_form->title(),
			'email'      => $email,
			'detail'     => $name,
			'ref'        => 'cf7-' . wp_generate_password( 16, false, false ),
		)
	);
}

add_action( 'wpcf7_mail_sent', function ( $contact_form ) {
	aprop_stats_on_cf7( $contact_form, 'ok' );
} );
add_action( 'wpcf7_mail_failed', function ( $contact_form ) {
	aprop_stats_on_cf7( $contact_form, 'error' );
} );

add_action( 'admin_menu', function () {
	add_menu_page(
		'Štatistiky',
		'Štatistiky',
		'manage_options',
		'aprop-prehlad',
		'aprop_stats_render_page',
		'dashicons-chart-bar',
		3
	);
} );

add_action( 'wp_dashboard_setup', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	wp_add_dashboard_widget( 'aprop_stats_widget', 'Štatistiky za 10 dní', 'aprop_stats_render_widget' );
} );

add_action( 'admin_post_aprop_ecomail_recheck', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Nemáte oprávnenie.' );
	}
	check_admin_referer( 'aprop_ecomail_recheck' );
	delete_transient( 'aprop_ecomail_health_v2' );
	wp_safe_redirect( admin_url( 'admin.php?page=aprop-prehlad' ) );
	exit;
} );

add_action( 'admin_head', function () {
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! $screen || $screen->id !== 'toplevel_page_aprop-prehlad' ) {
		return;
	}

	remove_all_actions( 'admin_notices' );
	remove_all_actions( 'all_admin_notices' );
	remove_all_actions( 'network_admin_notices' );
	remove_all_actions( 'user_admin_notices' );
}, 9999 );

add_action( 'admin_enqueue_scripts', function ( $hook ) {
	if ( $hook !== 'toplevel_page_aprop-prehlad' && $hook !== 'index.php' ) {
		return;
	}
	wp_register_style( 'aprop-stats', false );
	wp_enqueue_style( 'aprop-stats' );
	wp_add_inline_style(
		'aprop-stats',
		'body.toplevel_page_aprop-prehlad .notice,body.toplevel_page_aprop-prehlad .update-nag,body.toplevel_page_aprop-prehlad .updated{display:none!important}
		body.toplevel_page_aprop-prehlad .aprop-stats .notice{display:block!important}
		.aprop-stats{max-width:1100px}
		.aprop-stats-lead{color:#50575e;margin:4px 0 12px}
		.aprop-stats-status{display:flex;align-items:center;justify-content:space-between;gap:16px;margin:0 0 16px;padding:12px 16px;border-radius:12px;background:#e7f6ed;color:#146c36}
		.aprop-stats-status.is-bad{background:#fcf0f1;color:#8a2424}
		.aprop-stats-status p{margin:0;font-weight:600}
		.aprop-stats-status form{margin:0;flex-shrink:0}
		.aprop-stats-status .aprop-stats-status-note{display:block;margin-top:4px;font-weight:400}
		.aprop-stats-latest{background:#fff;border:1px solid #c3c4c7;border-radius:12px;padding:18px 20px}
		.aprop-stats-latest h2{margin:0 0 14px;font-size:16px;color:#1d2327}
		.aprop-stats-latest ul{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:16px;list-style:none;margin:0;padding:0}
		.aprop-stats-latest li{margin:0}
		.aprop-stats-latest span{display:block;font-size:13px;font-weight:600;color:#1d2327}
		.aprop-stats-latest strong{display:block;margin-top:4px;font-size:20px;line-height:1.3;color:#1d2327}
		.aprop-stats-cards{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px;margin:16px 0 18px}
		.aprop-stats-days{width:100%;border-collapse:separate;border-spacing:0;background:#fff;border:1px solid #c3c4c7;border-radius:12px;overflow:hidden;margin:0 0 22px}
		.aprop-stats-days th,.aprop-stats-days td{padding:12px 16px;text-align:left;border-bottom:1px solid #f0f0f1}
		.aprop-stats-days tr:last-child td{border-bottom:0}
		.aprop-stats-days th{font-size:13px;font-weight:600;color:#50575e}
		.aprop-stats-days .day{font-size:15px;font-weight:600;color:#1d2327}
		.aprop-stats-days .num{font-size:18px;font-weight:600;color:#1d2327}
		.aprop-stats-days tr.is-quiet .num{color:#a7aaad;font-weight:500}
		.aprop-stats-days tr.is-today{background:#f6f7f7}
		.aprop-stats-card{background:#fff;border:1px solid #dcdcde;border-radius:12px;padding:16px 18px}
		.aprop-stats-card h2{margin:0 0 8px;font-size:13px;font-weight:600;color:#50575e}
		.aprop-stats-card .aprop-stats-value{font-size:28px;line-height:1.15;font-weight:600}
		.aprop-stats-card p{margin:8px 0 0;color:#50575e}
		.aprop-stats-card.is-bad{border-color:#d63638}
		.aprop-stats-pill{display:inline-block;border-radius:999px;padding:2px 8px;font-size:12px;font-weight:600}
		.aprop-stats-pill.ok{background:#e7f6ed;color:#146c36}
		.aprop-stats-pill.bad{background:#fcf0f1;color:#8a2424}
		.aprop-stats h2.aprop-stats-section{margin:22px 0 8px}
		@media (max-width:1100px){.aprop-stats-cards{grid-template-columns:repeat(2,minmax(0,1fr))}.aprop-stats-latest ul{grid-template-columns:1fr}}'
	);
} );

function aprop_stats_latest_time( $candidates ) {
	$latest = '';
	foreach ( $candidates as $candidate ) {
		if ( $candidate && strcmp( $candidate, $latest ) > 0 ) {
			$latest = $candidate;
		}
	}
	return $latest;
}

function aprop_stats_latest_order_time() {
	if ( ! function_exists( 'wc_get_orders' ) ) {
		return '';
	}

	$orders = wc_get_orders(
		array(
			'limit'   => 1,
			'type'    => 'shop_order',
			'status'  => array( 'pending', 'processing', 'on-hold', 'completed' ),
			'orderby' => 'date',
			'order'   => 'DESC',
		)
	);

	if ( empty( $orders ) || ! $orders[0]->get_date_created() ) {
		return '';
	}

	return $orders[0]->get_date_created()->date( 'Y-m-d H:i:s' );
}

function aprop_stats_latest_form_time() {
	global $wpdb;

	$times = array();
	$table = $wpdb->prefix . 'wpml_mails';
	$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	if ( $found ) {
		$rows = $wpdb->get_results( "SELECT timestamp, subject, message FROM {$table} ORDER BY timestamp DESC" );
		foreach ( $rows as $row ) {
			if ( aprop_stats_form_label_from_subject( $row->subject ) === '' ) {
				continue;
			}
			if ( aprop_stats_is_excluded_email( aprop_stats_email_from_text( $row->message ) ) ) {
				continue;
			}
			$times[] = $row->timestamp;
			break;
		}
	}

	$logged_rows = $wpdb->get_results( "SELECT created_at, email FROM {$wpdb->prefix}aprop_stats_log WHERE event_type = 'form' ORDER BY created_at DESC LIMIT 30" );
	foreach ( $logged_rows as $row ) {
		if ( aprop_stats_is_excluded_email( $row->email ) ) {
			continue;
		}
		$times[] = $row->created_at;
		break;
	}

	return aprop_stats_latest_time( $times );
}

function aprop_stats_latest_newsletter_time() {
	global $wpdb;

	$times = array();
	$logged_rows = $wpdb->get_results( "SELECT created_at, email FROM {$wpdb->prefix}aprop_stats_log WHERE event_type = 'newsletter' AND status = 'ok' ORDER BY created_at DESC LIMIT 30" );
	foreach ( $logged_rows as $row ) {
		if ( aprop_stats_is_excluded_email( $row->email ) ) {
			continue;
		}
		$times[] = $row->created_at;
		break;
	}

	$notes = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT comment_post_ID, comment_date FROM {$wpdb->comments}
			WHERE comment_type = 'order_note' AND comment_content LIKE %s AND comment_content NOT LIKE %s
			ORDER BY comment_date DESC LIMIT 30",
			$wpdb->esc_like( 'Ecomail:' ) . '%',
			'%' . $wpdb->esc_like( 'zlyhalo' ) . '%'
		)
	);
	foreach ( $notes as $note ) {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $note->comment_post_ID ) : null;
		$email = $order ? $order->get_billing_email() : '';
		if ( aprop_stats_is_excluded_email( $email ) ) {
			continue;
		}
		$times[] = $note->comment_date;
		break;
	}

	return aprop_stats_latest_time( $times );
}

function aprop_stats_format_time( $mysql ) {
	$timestamp = strtotime( $mysql );
	if ( ! $timestamp ) {
		return '';
	}
	return wp_date( 'j. n. Y, H:i', $timestamp );
}

function aprop_stats_render_widget() {
	aprop_stats_install();
	$orders     = aprop_stats_orders();
	$forms      = aprop_stats_forms();
	$newsletter = aprop_stats_newsletter();
	$health     = aprop_stats_ecomail_health();
	$form_ok    = 0;
	foreach ( $forms as $form ) {
		if ( $form['status'] === 'ok' ) {
			$form_ok++;
		}
	}
	?>
	<ul>
		<li>Objednávky: <strong><?php echo (int) $orders['count']; ?></strong></li>
		<li>Newsletter: <strong><?php echo (int) $newsletter['ok']; ?></strong><?php echo $newsletter['error'] ? ' · neodoslané ' . (int) $newsletter['error'] : ''; ?></li>
		<li>Formuláre: <strong><?php echo (int) $form_ok; ?></strong></li>
	</ul>
	<p>
		<span class="aprop-stats-pill <?php echo $health['ok'] ? 'ok' : 'bad'; ?>"><?php echo esc_html( $health['message'] ); ?></span>
	</p>
	<p><a href="<?php echo esc_url( admin_url( 'admin.php?page=aprop-prehlad' ) ); ?>">Otvoriť štatistiky</a></p>
	<?php
}

function aprop_stats_render_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	aprop_stats_install();
	$orders     = aprop_stats_orders();
	$forms      = aprop_stats_forms();
	$newsletter = aprop_stats_newsletter();
	$failed_newsletters = aprop_stats_failed_newsletters();
	$health     = aprop_stats_ecomail_health();

	$form_ok    = array();
	$form_error = 0;
	foreach ( $forms as $form ) {
		if ( $form['status'] !== 'ok' ) {
			$form_error++;
			continue;
		}
		if ( ! isset( $form_ok[ $form['label'] ] ) ) {
			$form_ok[ $form['label'] ] = 0;
		}
		$form_ok[ $form['label'] ]++;
	}
	$form_total = array_sum( $form_ok );
	$order_labels = array( 'Kontaktný formulár', 'Záujem o kurzy', 'Odstúpenie od zmluvy' );
	uksort(
		$form_ok,
		function ( $a, $b ) use ( $order_labels ) {
			$ia = array_search( $a, $order_labels, true );
			$ib = array_search( $b, $order_labels, true );
			$ia = $ia === false ? 99 : $ia;
			$ib = $ib === false ? 99 : $ib;
			return $ia === $ib ? strcmp( $a, $b ) : $ia - $ib;
		}
	);
	?>
	<?php
	$feed = array();
	foreach ( $newsletter['rows'] as $row ) {
		$feed[] = array(
			'time'   => $row->created_at,
			'what'   => $row->label,
			'who'    => $row->email,
			'status' => $row->status,
			'detail' => $row->status === 'error' ? $row->detail : '',
		);
	}
	foreach ( array_slice( $forms, 0, 20 ) as $row ) {
		$who = trim( $row['name'] . ( $row['email'] ? ' · ' . $row['email'] : '' ), ' ·' );
		$feed[] = array(
			'time'   => $row['time'],
			'what'   => $row['label'],
			'who'    => $who,
			'status' => $row['status'],
			'detail' => $row['detail'],
		);
	}
	usort(
		$feed,
		function ( $a, $b ) {
			return strcmp( $b['time'], $a['time'] );
		}
	);
	$feed = array_slice( $feed, 0, 20 );

	$last_order = aprop_stats_latest_order_time();
	$last_form  = aprop_stats_latest_form_time();
	$last_news  = aprop_stats_latest_newsletter_time();
	$latest     = array(
		array(
			'label' => 'Posledná objednávka',
			'value' => $last_order ? aprop_stats_format_time( $last_order ) : 'zatiaľ žiadna',
		),
		array(
			'label' => 'Posledný formulár',
			'value' => $last_form ? aprop_stats_format_time( $last_form ) : 'zatiaľ žiadny',
		),
		array(
			'label' => 'Posledný newsletter',
			'value' => $last_news ? aprop_stats_format_time( $last_news ) : 'zatiaľ žiadny',
		),
	);
	?>
	<div class="wrap aprop-stats">
		<h1>Štatistiky</h1>

		<div class="aprop-stats-status<?php echo $health['ok'] ? '' : ' is-bad'; ?>">
			<p>
				<?php echo esc_html( $health['message'] ); ?>
				<?php if ( ! $health['ok'] ) : ?>
					<span class="aprop-stats-status-note">Nové prihlásenia z webu sa do Ecomailu neodosielajú. Tu ich uvidíte.</span>
				<?php endif; ?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'aprop_ecomail_recheck' ); ?>
				<input type="hidden" name="action" value="aprop_ecomail_recheck">
				<button class="button">Skontrolovať znova</button>
			</form>
		</div>

		<p class="aprop-stats-lead">Posledných 10 dní, od <?php echo esc_html( wp_date( 'j. n. Y', strtotime( aprop_stats_since() ) ) ); ?>.</p>

		<div class="aprop-stats-cards">
			<div class="aprop-stats-card">
				<h2>Objednávky</h2>
				<div class="aprop-stats-value"><?php echo (int) $orders['count']; ?></div>
				<p>za 10 dní</p>
			</div>
			<div class="aprop-stats-card<?php echo $newsletter['error'] ? ' is-bad' : ''; ?>">
				<h2>Newsletter</h2>
				<div class="aprop-stats-value"><?php echo (int) $newsletter['ok']; ?></div>
				<p><?php echo $newsletter['error'] ? (int) $newsletter['error'] . ' sa nepodarilo odoslať' : 'prihlásení'; ?></p>
			</div>
			<div class="aprop-stats-card">
				<h2>Formuláre</h2>
				<div class="aprop-stats-value"><?php echo (int) $form_total; ?></div>
				<p>
					<?php if ( $form_ok ) : ?>
						<?php foreach ( $form_ok as $label => $count ) : ?>
							<?php echo esc_html( $label ); ?>: <?php echo (int) $count; ?><br>
						<?php endforeach; ?>
					<?php else : ?>
						odoslaní
					<?php endif; ?>
					<?php if ( $form_error ) : ?>
						<br><?php echo (int) $form_error; ?> sa nepodarilo odoslať
					<?php endif; ?>
				</p>
			</div>
		</div>

		<table class="aprop-stats-days">
			<thead>
				<tr>
					<th>Deň</th>
					<th>Objednávky</th>
					<th>Newsletter</th>
					<th>Formuláre</th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( aprop_stats_daily( $forms, $newsletter['rows'], $orders['all'] ) as $day ) : ?>
				<?php $quiet_day = ! $day['orders'] && ! $day['newsletter'] && ! $day['forms']; ?>
				<tr class="<?php echo trim( ( $day['today'] ? 'is-today ' : '' ) . ( $quiet_day ? 'is-quiet' : '' ) ); ?>">
					<td class="day"><?php echo esc_html( $day['label'] ); ?></td>
					<td class="num"><?php echo (int) $day['orders']; ?></td>
					<td class="num"><?php echo (int) $day['newsletter']; ?></td>
					<td class="num"><?php echo (int) $day['forms']; ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>

		<?php if ( empty( $orders['recent'] ) && ! $feed ) : ?>
			<div class="aprop-stats-latest">
				<h2>Naposledy na webe</h2>
				<ul>
					<?php foreach ( $latest as $item ) : ?>
						<li>
							<span><?php echo esc_html( $item['label'] ); ?></span>
							<strong><?php echo esc_html( $item['value'] ); ?></strong>
						</li>
					<?php endforeach; ?>
				</ul>
			</div>
		<?php endif; ?>

		<?php if ( ! empty( $orders['recent'] ) ) : ?>
			<h2 class="aprop-stats-section">Objednávky</h2>
			<table class="widefat striped">
				<thead><tr><th>Číslo</th><th>Dátum</th><th>Suma</th></tr></thead>
				<tbody>
				<?php foreach ( $orders['recent'] as $row ) : ?>
					<?php
					$order  = function_exists( 'wc_get_order' ) ? wc_get_order( $row->order_id ) : null;
					$number = $order ? $order->get_order_number() : $row->order_id;
					$url    = $order ? $order->get_edit_order_url() : '';
					?>
					<tr>
						<td><?php echo $url ? '<a href="' . esc_url( $url ) . '">#' . esc_html( $number ) . '</a>' : '#' . esc_html( $number ); ?></td>
						<td><?php echo esc_html( aprop_stats_format_time( $row->date_created ) ); ?></td>
						<td><?php echo wp_kses_post( aprop_stats_money( $row->total_sales ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>

		<?php if ( $feed ) : ?>
			<h2 class="aprop-stats-section">Newsletter a formuláre</h2>
			<table class="widefat striped">
				<thead><tr><th>Dátum</th><th>Čo</th><th>Kto</th><th>Stav</th></tr></thead>
				<tbody>
				<?php foreach ( $feed as $row ) : ?>
					<tr>
						<td><?php echo esc_html( aprop_stats_format_time( $row['time'] ) ); ?></td>
						<td><?php echo esc_html( $row['what'] ); ?></td>
						<td>
							<?php echo esc_html( $row['who'] ); ?>
							<?php if ( $row['detail'] ) : ?>
								<br><span style="color:#8a2424"><?php echo esc_html( $row['detail'] ); ?></span>
							<?php endif; ?>
						</td>
						<td><?php echo $row['status'] === 'ok' ? 'Odoslané' : 'Nepodarilo sa'; ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>

		<h2 class="aprop-stats-section">Newsletter, ktoré neprešli</h2>
		<?php if ( $failed_newsletters ) : ?>
			<table class="widefat striped">
				<thead><tr><th>Dátum</th><th>Odkiaľ</th><th>E-mail</th><th>Dôvod</th></tr></thead>
				<tbody>
				<?php foreach ( $failed_newsletters as $row ) : ?>
					<tr>
						<td><?php echo esc_html( aprop_stats_format_time( $row->created_at ) ); ?></td>
						<td><?php echo esc_html( $row->label ); ?></td>
						<td><?php echo esc_html( $row->email ); ?></td>
						<td><?php echo esc_html( $row->detail ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php else : ?>
			<p>Žiadne neúspešné prihlásenia.</p>
		<?php endif; ?>
	</div>
	<?php
}
