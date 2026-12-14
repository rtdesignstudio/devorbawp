<?php
/**
 * WooCommerce emails in the order or recipient language (spec §5.12): customer emails in the
 * order language (also when sent later from the admin), account emails in the user's language,
 * admin emails in the recipient's profile language; the locale and the language are restored
 * afterwards; translated email settings (§5.13) and product names are used. Emails are caught
 * with pre_wp_mail: nothing is sent.
 */

use DeVorba\Core\Context;
use DeVorba\Integrations\Woocommerce\Emails;
use DeVorba\Integrations\Woocommerce\Orders;
use DeVorba\Strings\Store;

require_once __DIR__ . '/lib-woo.php';

/**
 * Run $send and return the emails it would have sent: to, subject, message, and the locale and
 * language in force when wp_mail() was called.
 *
 * WordPress switches only to installed locales (WP_Locale_Switcher reads them once): the test
 * site has the WooCommerce catalogs but not the core ones, which a site in these languages has,
 * and the language pack tests need them missing. So ro_RO and ru_RU count as installed while
 * $send runs.
 */
function devorba_test_emails( callable $send ): array {
	$switcher  = $GLOBALS['wp_locale_switcher'];
	$available = new \ReflectionProperty( \WP_Locale_Switcher::class, 'available_languages' );
	$available->setAccessible( true );
	$installed = $available->getValue( $switcher );
	$available->setValue( $switcher, array_values( array_unique( array_merge( (array) $installed, array( 'ro_RO', 'ru_RU' ) ) ) ) );
	$mails   = array();
	$capture = static function ( $short, $atts ) use ( &$mails ) {
		$mails[] = array(
			'to'      => is_array( $atts['to'] ) ? implode( ',', $atts['to'] ) : (string) $atts['to'],
			'subject' => (string) $atts['subject'],
			'message' => (string) $atts['message'],
			'locale'  => determine_locale(),
			'lang'    => Context::current(),
		);
		return true;
	};
	add_filter( 'pre_wp_mail', $capture, 10, 2 );
	try {
		$send();
	} finally {
		remove_filter( 'pre_wp_mail', $capture, 10 );
		$available->setValue( $switcher, $installed );
	}
	return $mails;
}

/**
 * The first captured email sent to $to.
 */
function devorba_test_email_to( array $mails, string $to ): array {
	foreach ( $mails as $mail ) {
		if ( false !== stripos( $mail['to'], $to ) ) {
			return $mail;
		}
	}
	devorba_assert( false, 'an email was sent to ' . $to . ' (sent: ' . implode( '; ', wp_list_pluck( $mails, 'to' ) ) . ')' );
	return array( 'to' => '', 'subject' => '', 'message' => '', 'locale' => '', 'lang' => '' );
}

/**
 * A WooCommerce email object by class name.
 */
function devorba_test_wc_email( string $class ): \WC_Email {
	$emails = WC()->mailer()->get_emails();
	devorba_assert( isset( $emails[ $class ] ), $class . ' is registered' );
	return $emails[ $class ];
}

/**
 * Whether the WooCommerce Russian catalog is installed in the test site (ruling R3).
 */
function devorba_test_woo_ru_mo(): bool {
	if ( file_exists( WP_LANG_DIR . '/plugins/woocommerce-ru_RU.mo' ) ) {
		return true;
	}
	echo "SKIP: WooCommerce ru_RU catalog not installed (bin/dev-setup.sh copies it when the source has it): Russian WooCommerce texts not checked\n";
	return false;
}

function devorba_test_has_cyrillic( string $text ): bool {
	return 1 === preg_match( '/\p{Cyrillic}/u', $text );
}

/**
 * A saved order in $lang for ana@example.test, with one line of product $product_id, in $status.
 */
function devorba_test_email_order( string $lang, int $product_id, string $status = 'pending' ): \WC_Order {
	$order = new \WC_Order();
	$order->set_billing_email( 'ana@example.test' );
	$order->set_billing_first_name( 'Ana' );
	$order->add_product( wc_get_product( $product_id ), 1 );
	$order->update_meta_data( Orders::META, $lang );
	$order->set_status( $status );
	$order->calculate_totals();
	$order->save();
	return wc_get_order( $order->get_id() );
}

/**
 * The product group Ceai (ro) / Tea (en) / Чай (ru).
 *
 * @return int[] [ ro, en, ru ]
 */
function devorba_test_email_products(): array {
	$ids   = devorba_woo_trio( devorba_woo_simple( 'Ceai', 'ro' ) );
	$names = array( 1 => 'Tea', 2 => 'Чай' );
	foreach ( $names as $i => $name ) {
		$product = wc_get_product( $ids[ $i ] );
		$product->set_name( $name );
		$product->save();
	}
	return $ids;
}

/**
 * The user with $email (created as an administrator when missing), with profile locale $locale.
 */
function devorba_test_email_user( string $email, string $locale, string $role = 'administrator' ): int {
	$user = get_user_by( 'email', $email );
	$id   = $user instanceof \WP_User ? (int) $user->ID : (int) wp_insert_user(
		array(
			'user_login' => 'u' . wp_generate_password( 8, false ),
			'user_email' => $email,
			'user_pass'  => wp_generate_password(),
			'role'       => $role,
		)
	);
	devorba_assert( $id > 0, 'user ' . $email . ' exists' );
	update_user_meta( $id, 'locale', $locale );
	clean_user_cache( $id );
	return $id;
}

function test_woo_customer_email_in_order_language() {
	list( $ro ) = devorba_test_email_products();
	$order      = devorba_test_email_order( 'ru', $ro );
	devorba_test_request( home_url_raw( '/' ) );
	$mails = devorba_test_emails(
		static function () use ( $order ) {
			$order->update_status( 'processing' );
		}
	);
	$mail = devorba_test_email_to( $mails, 'ana@example.test' );
	devorba_assert_eq( $mail['locale'], 'ru_RU', 'the customer email is rendered in the order locale' );
	devorba_assert_eq( $mail['lang'], 'ru', 'the customer email is rendered in the order language' );
	devorba_assert( false !== strpos( $mail['message'], 'Чай' ), 'the product name is the Russian translation' );
	devorba_assert( false === strpos( $mail['message'], 'Ceai' ), 'the original product name is not shown' );
	if ( devorba_test_woo_ru_mo() ) {
		devorba_assert( devorba_test_has_cyrillic( $mail['subject'] ), 'the subject is the Russian WooCommerce text: ' . $mail['subject'] );
		devorba_assert( false === strpos( $mail['subject'], 'has been received' ), 'the subject is not the English text' );
		devorba_assert( false === strpos( $mail['message'], 'Thank you for your order' ), 'the heading is not the English text' );
	}
	devorba_assert_eq( Context::current(), 'ro', 'the request language is back to ro' );
}

function test_woo_admin_triggered_email_language() {
	list( $ro ) = devorba_test_email_products();
	$order      = devorba_test_email_order( 'en', $ro, 'processing' );
	$admin      = devorba_test_email_user( 'shop-admin@example.test', 'ro_RO' );
	wp_set_current_user( $admin );
	set_current_screen( 'woocommerce_page_wc-orders' );
	Context::reset();
	devorba_assert_eq( determine_locale(), 'ro_RO', 'the admin works in ro_RO' );
	$mails = devorba_test_emails(
		static function () use ( $order ) {
			$order->update_status( 'completed' );
		}
	);
	$mail = devorba_test_email_to( $mails, 'ana@example.test' );
	devorba_assert_eq( $mail['locale'], 'en_US', 'the email sent from the admin is in the order locale, not the admin one' );
	devorba_assert_eq( $mail['lang'], 'en', 'the email sent from the admin is in the order language' );
	devorba_assert( false !== strpos( $mail['message'], 'Tea' ), 'the product name is the English translation' );
	devorba_assert( ! devorba_test_has_cyrillic( $mail['subject'] ), 'the subject is English: ' . $mail['subject'] );
	devorba_assert_eq( determine_locale(), 'ro_RO', 'the admin locale is back to ro_RO' );
}

function test_woo_admin_email_in_admin_language() {
	list( $ro ) = devorba_test_email_products();
	$email      = devorba_test_wc_email( 'WC_Email_New_Order' );
	$to         = (string) $email->get_recipient();
	devorba_assert( is_email( $to ), 'the new order email has a recipient' );
	// Profile en_US: neither the order language (ru), the request language (ru) nor the default (ro).
	devorba_test_email_user( $to, 'en_US' );
	$order = devorba_test_email_order( 'ru', $ro );
	devorba_test_request( home_url_raw( '/ru/' ) );
	$mails = devorba_test_emails(
		static function () use ( $email, $order ) {
			$email->trigger( $order->get_id(), $order );
		}
	);
	$mail = devorba_test_email_to( $mails, $to );
	devorba_assert_eq( $mail['locale'], 'en_US', 'the admin email is in the recipient profile locale' );
	devorba_assert_eq( $mail['lang'], 'en', 'the admin email is in the recipient profile language' );
	devorba_assert( ! devorba_test_has_cyrillic( $mail['subject'] ), 'the admin email is not in the order language: ' . $mail['subject'] );
	devorba_assert( false !== strpos( $mail['message'], 'Tea' ), 'the product name is the English one' );
	devorba_assert_eq( Emails::recipient_language( $email ), 'en', 'recipient_language() of the admin email is en' );

	// A recipient without a profile language: the default language (ro).
	update_user_meta( (int) get_user_by( 'email', $to )->ID, 'locale', '' );
	clean_user_cache( (int) get_user_by( 'email', $to )->ID );
	devorba_assert_eq( Emails::recipient_language( $email ), 'ro', 'without a profile language the admin email is in the default language' );
	$second = devorba_test_email_order( 'ru', $ro );
	$mails  = devorba_test_emails(
		static function () use ( $email, $second ) {
			$email->trigger( $second->get_id(), $second );
		}
	);
	devorba_assert_eq( devorba_test_email_to( $mails, $to )['lang'], 'ro', 'the admin email without a profile language is sent in ro' );
}

function test_woo_account_email_in_user_language() {
	devorba_test_langs();
	$user = devorba_test_email_user( 'ivan@example.test', 'ru_RU', 'customer' );
	devorba_test_request( home_url_raw( '/en/' ) );
	$email = devorba_test_wc_email( 'WC_Email_Customer_New_Account' );
	$mails = devorba_test_emails(
		static function () use ( $email, $user ) {
			$email->trigger( $user, '', true );
		}
	);
	$mail = devorba_test_email_to( $mails, 'ivan@example.test' );
	devorba_assert_eq( $mail['locale'], 'ru_RU', 'the account email is in the user locale' );
	devorba_assert_eq( $mail['lang'], 'ru', 'the account email is in the user language' );
	if ( devorba_test_woo_ru_mo() ) {
		devorba_assert( devorba_test_has_cyrillic( $mail['subject'] ), 'the account email subject is Russian: ' . $mail['subject'] );
	}
	devorba_assert_eq( Emails::recipient_language( $email ), 'ru', 'recipient_language() of the account email is ru' );

	// A user without a profile language: the language of the request (registration on /en/).
	update_user_meta( $user, 'locale', '' );
	clean_user_cache( $user );
	$mails = devorba_test_emails(
		static function () use ( $email, $user ) {
			$email->trigger( $user, '', true );
		}
	);
	devorba_assert_eq( devorba_test_email_to( $mails, 'ivan@example.test' )['lang'], 'en', 'without a profile language the account email follows the request language' );
}

function test_woo_email_restores_locale() {
	list( $ro ) = devorba_test_email_products();
	$order      = devorba_test_email_order( 'ru', $ro, 'processing' );
	devorba_test_request( home_url_raw( '/en/' ) );
	$locale = determine_locale();
	$lang   = Context::current();
	devorba_assert_eq( $lang, 'en', 'the request is in en' );
	$email = devorba_test_wc_email( 'WC_Email_Customer_Processing_Order' );
	$mails = devorba_test_emails(
		static function () use ( $email, $order ) {
			$email->trigger( $order->get_id(), $order );
		}
	);
	devorba_assert_eq( devorba_test_email_to( $mails, 'ana@example.test' )['lang'], 'ru', 'the email was in ru' );
	devorba_assert_eq( determine_locale(), $locale, 'determine_locale() is restored' );
	devorba_assert_eq( Context::current(), $lang, 'Context::current() is restored' );
	devorba_assert( ! is_locale_switched(), 'no locale switch is left open' );
	devorba_assert_eq( __( 'Thank you for your order', 'woocommerce' ), 'Thank you for your order', 'the WooCommerce texts are back to the request locale' );
	devorba_assert( ! devorba_test_has_cyrillic( (string) apply_filters( 'woocommerce_order_item_name', 'Ceai', current( $order->get_items() ), false ) ), 'product names are no longer mapped after the email' );

	// A disabled email: nothing is sent and everything is restored too.
	$settings            = get_option( 'woocommerce_customer_processing_order_settings', array() );
	$settings            = is_array( $settings ) ? $settings : array();
	$settings['enabled'] = 'no';
	update_option( 'woocommerce_customer_processing_order_settings', $settings );
	$email->init_settings();
	$email->enabled = 'no';
	try {
		$mails = devorba_test_emails(
			static function () use ( $email, $order ) {
				$email->trigger( $order->get_id(), $order );
			}
		);
		devorba_assert_eq( count( $mails ), 0, 'a disabled email is not sent' );
		devorba_assert_eq( determine_locale(), $locale, 'determine_locale() is restored after a disabled email' );
		devorba_assert_eq( Context::current(), $lang, 'Context::current() is restored after a disabled email' );
	} finally {
		delete_option( 'woocommerce_customer_processing_order_settings' );
		$email->init_settings();
		$email->enabled = 'yes';
	}
}

function test_woo_email_translated_setting() {
	list( $ro ) = devorba_test_email_products();
	$option     = 'woocommerce_customer_processing_order_settings';
	$email      = devorba_test_wc_email( 'WC_Email_Customer_Processing_Order' );
	update_option(
		$option,
		array(
			'enabled'            => 'yes',
			'subject'            => 'Comanda ta {order_number}',
			'heading'            => '',
			'additional_content' => '',
			'email_type'         => 'html',
		)
	);
	$id = Store::register( 'admin_texts_' . $option, '[' . $option . ']subject', 'Comanda ta {order_number}' );
	Store::set_translation( $id, 'ru', 'Ваш заказ {order_number}' );
	// A new request: the language maps already read in this one predate the translation.
	devorba_test_request( home_url_raw( '/' ) );
	try {
		$order = devorba_test_email_order( 'ru', $ro, 'processing' );
		$ro_order = devorba_test_email_order( 'ro', $ro, 'processing' );
		// The email object was built before the setting changed (as on a real request).
		$held  = $email->settings;
		$mails = devorba_test_emails(
			static function () use ( $email, $order, $ro_order ) {
				$email->trigger( $order->get_id(), $order );
				$email->trigger( $ro_order->get_id(), $ro_order );
			}
		);
		devorba_assert_eq( count( $mails ), 2, 'two emails were sent' );
		devorba_assert_eq( $mails[0]['subject'], 'Ваш заказ ' . $order->get_order_number(), 'the ru email uses the translated subject' );
		devorba_assert_eq( $mails[1]['subject'], 'Comanda ta ' . $ro_order->get_order_number(), 'the ro email uses the original subject' );
		devorba_assert_eq( $email->settings, $held, 'the email object holds the settings it held before' );

		// Sent from the admin (translations of the Strings screen are otherwise off there).
		$admin = devorba_test_email_user( 'shop-admin@example.test', 'ro_RO' );
		wp_set_current_user( $admin );
		set_current_screen( 'woocommerce_page_wc-orders' );
		Context::reset();
		$mails = devorba_test_emails(
			static function () use ( $email, $order ) {
				$email->trigger( $order->get_id(), $order );
			}
		);
		devorba_assert_eq( devorba_test_email_to( $mails, 'ana@example.test' )['subject'], 'Ваш заказ ' . $order->get_order_number(), 'an email sent from the admin uses the translated subject too' );
		devorba_assert_eq( get_option( $option )['subject'], 'Comanda ta {order_number}', 'the admin reads the original setting afterwards' );
	} finally {
		delete_option( $option );
		$email->init_settings();
	}
}

function test_woo_email_missing_product_translation() {
	devorba_test_langs();
	$ro    = devorba_woo_simple( 'Ceai verde', 'ro' );
	$order = devorba_test_email_order( 'ru', $ro, 'processing' );
	$email = devorba_test_wc_email( 'WC_Email_Customer_Processing_Order' );
	$errors = array();
	set_error_handler(
		static function ( $no, $message, $file = '', $line = 0 ) use ( &$errors ) {
			if ( false !== strpos( (string) $file, DEVORBA_PATH ) ) {
				$errors[] = $message . ' in ' . $file . ':' . $line;
			}
			return false;
		}
	);
	try {
		$mails = devorba_test_emails(
			static function () use ( $email, $order ) {
				$email->trigger( $order->get_id(), $order );
			}
		);
	} finally {
		restore_error_handler();
	}
	$mail = devorba_test_email_to( $mails, 'ana@example.test' );
	devorba_assert( false !== strpos( $mail['message'], 'Ceai verde' ), 'a product without a ru translation keeps its original name' );
	devorba_assert_eq( $mail['lang'], 'ru', 'the email is still in ru' );
	devorba_assert_eq( $errors, array(), 'no PHP notices from DeVorba' );
}

function test_woo_emails_one_language_untouched() {
	devorba_test_langs( array( 'ro' ) );
	$ro    = devorba_woo_simple( 'Ceai', 'ro' );
	$order = devorba_test_email_order( 'ru', $ro, 'processing' );
	$email = devorba_test_wc_email( 'WC_Email_Customer_Processing_Order' );
	$mails = devorba_test_emails(
		static function () use ( $email, $order ) {
			$email->trigger( $order->get_id(), $order );
		}
	);
	$mail = devorba_test_email_to( $mails, 'ana@example.test' );
	devorba_assert_eq( $mail['locale'], determine_locale(), 'with one language the email keeps the WooCommerce locale' );
}

function test_woo_later_emails_in_order_language() {
	list( $ro ) = devorba_test_email_products();
	$order      = devorba_test_email_order( 'ru', $ro, 'processing' );
	devorba_test_request( home_url_raw( '/en/' ) );
	$mails = devorba_test_emails(
		static function () use ( $order ) {
			// Customer note: the trigger gets array( 'order_id' => ..., 'customer_note' => ... ).
			$order->add_order_note( 'Coletul a plecat', 1 );
			// Invoice / order details sent from the order screen: the trigger gets the order.
			WC()->mailer()->customer_invoice( $order );
			// Partial refund: the trigger gets the order id.
			wc_create_refund(
				array(
					'order_id' => $order->get_id(),
					'amount'   => 1,
					'reason'   => 'test',
				)
			);
		}
	);
	$to_customer = array_values(
		array_filter(
			$mails,
			static function ( $mail ) {
				return false !== stripos( $mail['to'], 'ana@example.test' );
			}
		)
	);
	devorba_assert_eq( count( $to_customer ), 3, 'note, invoice and refund emails were sent: ' . implode( ' | ', wp_list_pluck( $mails, 'subject' ) ) );
	foreach ( $to_customer as $mail ) {
		devorba_assert_eq( $mail['lang'], 'ru', 'in the order language: ' . $mail['subject'] );
		devorba_assert_eq( $mail['locale'], 'ru_RU', 'in the order locale: ' . $mail['subject'] );
	}
	devorba_assert_eq( Context::current(), 'en', 'the request language is back to en' );
}

function test_woo_partial_refund_emails_keep_settings() {
	list( $ro ) = devorba_test_email_products();
	$option     = 'woocommerce_customer_refunded_order_settings';
	$email      = devorba_test_wc_email( 'WC_Email_Customer_Refunded_Order' );
	update_option(
		$option,
		array(
			'enabled'            => 'yes',
			'subject_full'       => '',
			'subject_partial'    => 'Rambursare {order_number}',
			'heading_full'       => '',
			'heading_partial'    => '',
			'additional_content' => '',
			'email_type'         => 'html',
		)
	);
	$id = Store::register( 'admin_texts_' . $option, '[' . $option . ']subject_partial', 'Rambursare {order_number}' );
	Store::set_translation( $id, 'ru', 'Возврат {order_number}' );
	devorba_test_request( home_url_raw( '/' ) );
	// The shared email object as WooCommerce builds it (an earlier test sent a refund with it).
	$email->id = 'customer_refunded_order';
	$email->init_settings();
	try {
		$order = devorba_test_email_order( 'ru', $ro, 'processing' );
		// Two partial refunds in one request: the email changes its id to
		// customer_partially_refunded_order while it is sent (no option of that name exists).
		$mails = devorba_test_emails(
			static function () use ( $order ) {
				foreach ( array( 1, 2 ) as $amount ) {
					wc_create_refund(
						array(
							'order_id' => $order->get_id(),
							'amount'   => $amount,
						)
					);
				}
			}
		);
		$subjects = array_values( wp_list_pluck( $mails, 'subject' ) );
		devorba_assert_eq( $subjects, array( 'Возврат ' . $order->get_order_number(), 'Возврат ' . $order->get_order_number() ), 'both partial refund emails use the translated custom subject' );
		devorba_assert_eq( $email->get_option( 'subject_partial' ), 'Rambursare {order_number}', 'the email keeps its custom setting afterwards' );
	} finally {
		delete_option( $option );
		$email->id = 'customer_refunded_order';
		$email->init_settings();
	}
}

function test_woo_email_sent_note_in_site_language() {
	if ( ! class_exists( '\Automattic\WooCommerce\Internal\Email\EmailLogger' ) ) {
		echo "SKIP: this WooCommerce adds no order note when an email is sent\n";
		return;
	}
	list( $ro ) = devorba_test_email_products();
	$order      = devorba_test_email_order( 'ru', $ro );
	devorba_test_request( home_url_raw( '/' ) );
	$mails = devorba_test_emails(
		static function () use ( $order ) {
			$order->update_status( 'processing' );
		}
	);
	devorba_test_email_to( $mails, 'ana@example.test' );
	$notes = array();
	foreach ( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) as $note ) {
		if ( false !== strpos( $note->content, '“' ) || false !== strpos( $note->content, '"' ) || false !== strpos( $note->content, '«' ) || false !== strpos( $note->content, '„' ) ) {
			$notes[] = $note->content;
		}
	}
	devorba_assert( count( $notes ) > 0, 'a note says the email was sent' );
	if ( devorba_test_woo_ru_mo() ) {
		foreach ( $notes as $note ) {
			devorba_assert( ! devorba_test_has_cyrillic( $note ), 'the note is written in the site language, not the email language: ' . $note );
		}
	}
	devorba_assert_eq( Context::current(), 'ro', 'the request language is back to ro' );
	devorba_assert_eq( determine_locale(), get_locale(), 'the locale is back' );
}
