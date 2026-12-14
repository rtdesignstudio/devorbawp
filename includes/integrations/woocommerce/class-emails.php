<?php
/**
 * WooCommerce emails in the order or recipient language (spec §5.12).
 *
 * - Customer emails about an order are in the order language (Orders::language()), also when
 *   they are sent later from the admin ("completed", customer note, invoice, refund).
 * - Account emails (new account, password reset) are in the user's profile language, else in the
 *   language of the request (the page the visitor registered or asked a new password on).
 * - Admin emails (new, cancelled, failed order) are in the recipient's profile language, else in
 *   the default language.
 *
 * Built on WooCommerce's own locale mechanism: every email calls WC_Email::setup_locale() first
 * thing in trigger() and restore_locale() when done. The filters of those two calls
 * (woocommerce_allow_switching_email_locale / woocommerce_allow_restoring_email_locale, with the
 * email) do the switch here instead of WooCommerce's switch to the site locale:
 * - the language (Context::switch_to()) and the locale (switch_to_locale(), WooCommerce texts
 *   reloaded the way wc_switch_to_site_locale() does), so WooCommerce's, ours and the theme's
 *   texts follow;
 * - the translations of the Strings screen are forced on (Gettext::force()), so the translated
 *   email settings (§5.13) and site title are used also for an email sent from the admin, cron or
 *   WP-CLI, where they are otherwise off; the email re-reads its settings option (it read it
 *   once when it was built) and gets back the array it held when restored;
 * - the product names of the order lines are the translations in that language, when published.
 * restore_locale() undoes all of it, in reverse order. Switches nest (an email sent while another
 * is rendered), one frame per email.
 * - What WooCommerce does once the email is sent (woocommerce_email_sent: the order note "Email
 *   … sent.") runs in the default language again, so the note is not half in the email's
 *   language and half in the site's (the email title).
 *
 * setup_locale() runs before trigger() reads its arguments into the email, so the order or user
 * is read from the arguments of that trigger() call (the calling frame). An email whose trigger
 * gives neither is sent in the current language.
 *
 * With a single language nothing changes (WooCommerce switches to the site locale as usual).
 *
 * @package DeVorba
 */

namespace DeVorba\Integrations\Woocommerce;

use DeVorba\Core\Context;
use DeVorba\Core\Languages;
use DeVorba\Core\Settings;
use DeVorba\Core\Translations;
use DeVorba\Strings\Gettext;

defined( 'ABSPATH' ) || exit;

class Emails {

	/**
	 * Emails about a user account: the trigger's first argument is the user (id or login).
	 */
	const ACCOUNT_EMAILS = array( 'customer_new_account', 'customer_reset_password' );

	/**
	 * Open setup_locale() calls, innermost last: [ email, state ]. state is null when this class
	 * left the email to WooCommerce, else what switch_to() changed.
	 *
	 * @var array
	 */
	private static $frames = array();

	/**
	 * Option holding each email's settings, by object: the one of its id when first seen here.
	 * Some emails change their id while they are sent (the refund email becomes
	 * customer_partially_refunded_order, which has no option).
	 *
	 * @var string[]
	 */
	private static $option_keys = array();

	/**
	 * Switches made for woocommerce_email_sent, innermost last: [ email, state ].
	 *
	 * @var array
	 */
	private static $sent_frames = array();

	public static function init(): void {
		add_filter( 'woocommerce_allow_switching_email_locale', array( __CLASS__, 'on_setup_locale' ), 20, 2 );
		add_filter( 'woocommerce_allow_restoring_email_locale', array( __CLASS__, 'on_restore_locale' ), 20, 2 );
		add_filter( 'woocommerce_order_item_name', array( __CLASS__, 'filter_item_name' ), 10, 2 );
		// Around WooCommerce's own listener (10), which writes the order note.
		add_action( 'woocommerce_email_sent', array( __CLASS__, 'before_sent' ), 9, 3 );
		add_action( 'woocommerce_email_sent', array( __CLASS__, 'after_sent' ), 11, 3 );
	}

	/**
	 * woocommerce_email_sent (before WooCommerce): back to the default language while WooCommerce
	 * notes the email on the order.
	 *
	 * @param mixed $sent
	 * @param mixed $id
	 * @param mixed $email
	 */
	public static function before_sent( $sent, $id = '', $email = null ): void {
		$frame = $email instanceof \WC_Email ? self::open_frame( $email ) : null;
		$lang  = devorba_default_language();
		if ( null === $frame || null === $frame[1] || $frame[1]['lang'] === $lang ) {
			self::$sent_frames[] = array( $email, null );
			return;
		}
		self::$sent_frames[] = array( $email, self::switch_to( $email, $lang ) );
	}

	/**
	 * woocommerce_email_sent (after WooCommerce): back to the email's language.
	 *
	 * @param mixed $sent
	 * @param mixed $id
	 * @param mixed $email
	 */
	public static function after_sent( $sent, $id = '', $email = null ): void {
		$frame = array_pop( self::$sent_frames );
		if ( is_array( $frame ) && null !== $frame[1] && $frame[0] instanceof \WC_Email ) {
			self::switch_back( $frame[0], $frame[1] );
		}
	}

	/**
	 * The innermost open setup_locale() frame of $email, or null.
	 */
	private static function open_frame( \WC_Email $email ): ?array {
		for ( $i = count( self::$frames ) - 1; $i >= 0; $i-- ) {
			if ( self::$frames[ $i ][0] === $email ) {
				return self::$frames[ $i ];
			}
		}
		return null;
	}

	/**
	 * The language an email is written in: customer emails about an order in the order language;
	 * account emails in the user's profile language, else the current one; admin emails in the
	 * recipient's profile language, else the default one.
	 *
	 * @param mixed $object What the email is about (WC_Order, WP_User); null reads $email->object,
	 *                      false means unknown (the current language).
	 */
	public static function recipient_language( \WC_Email $email, $object = null ): string {
		if ( ! $email->is_customer_email() ) {
			return self::admin_language( $email );
		}
		$object = null === $object ? $email->object : $object;
		if ( $object instanceof \WC_Order ) {
			return Orders::language( $object );
		}
		if ( $object instanceof \WP_User ) {
			$lang = self::user_language( (int) $object->ID );
			if ( null !== $lang ) {
				return $lang;
			}
		}
		$current = Context::current();
		return Context::ALL === $current ? devorba_default_language() : $current;
	}

	/**
	 * woocommerce_allow_switching_email_locale (WC_Email::setup_locale()): switch to the email's
	 * language and tell WooCommerce not to switch to the site locale.
	 *
	 * @param mixed $allow
	 * @param mixed $email
	 * @return mixed
	 */
	public static function on_setup_locale( $allow, $email = null ) {
		if ( ! $email instanceof \WC_Email ) {
			return $allow;
		}
		if ( ! $allow || ! Module::active() ) {
			// Another plugin turned the switch off, or a single language: left to WooCommerce.
			self::$frames[] = array( $email, null );
			return $allow;
		}
		$lang           = self::recipient_language( $email, self::trigger_object( $email ) );
		self::$frames[] = array( $email, self::switch_to( $email, $lang ) );
		return false;
	}

	/**
	 * woocommerce_allow_restoring_email_locale (WC_Email::restore_locale()): undo the switch of
	 * this email.
	 *
	 * @param mixed $allow
	 * @param mixed $email
	 * @return mixed
	 */
	public static function on_restore_locale( $allow, $email = null ) {
		if ( ! $email instanceof \WC_Email || array() === self::$frames ) {
			return $allow;
		}
		$frame = end( self::$frames );
		if ( $frame[0] !== $email ) {
			return $allow;
		}
		array_pop( self::$frames );
		if ( null === $frame[1] ) {
			return $allow;
		}
		self::switch_back( $email, $frame[1] );
		return false;
	}

	/**
	 * woocommerce_order_item_name while an email is rendered in a language: the name of the
	 * product's published translation in that language; the stored name otherwise (no
	 * translation, or the product is already in that language).
	 *
	 * @param mixed $name
	 * @param mixed $item
	 * @return mixed
	 */
	public static function filter_item_name( $name, $item = null ) {
		$lang = self::current_email_language();
		if ( null === $lang || ! $item instanceof \WC_Order_Item_Product ) {
			return $name;
		}
		$variation = (int) $item->get_variation_id();
		$id        = $variation > 0 ? $variation : (int) $item->get_product_id();
		if ( $id <= 0 ) {
			return $name;
		}
		$translated = $variation > 0 ? Variations::translated_variation( $id, $lang ) : Translations::translation( 'post_product', $id, $lang );
		if ( null === $translated || $translated === $id || 'publish' !== get_post_status( $translated ) ) {
			return $name;
		}
		$product = wc_get_product( $translated );
		return $product instanceof \WC_Product && '' !== $product->get_name() ? $product->get_name() : $name;
	}

	/**
	 * Language of the innermost email being rendered by this class, null outside one.
	 */
	private static function current_email_language(): ?string {
		for ( $i = count( self::$frames ) - 1; $i >= 0; $i-- ) {
			if ( null !== self::$frames[ $i ][1] ) {
				return self::$frames[ $i ][1]['lang'];
			}
		}
		return null;
	}

	/**
	 * Switch the language, the locale and the email's settings to $lang.
	 *
	 * @return array What changed, for switch_back().
	 */
	private static function switch_to( \WC_Email $email, string $lang ): array {
		$language = Languages::get( $lang );
		$locale   = null !== $language && '' !== $language['locale'] ? $language['locale'] : determine_locale();
		Gettext::force( true );
		// The locale first: on the front end the locale follows the language (Front::filter_locale()),
		// so after Context::switch_to() WordPress would see no change and keep the loaded texts.
		$switched      = switch_to_locale( $locale );
		$plugin_locale = false;
		if ( $switched ) {
			// As wc_switch_to_site_locale(): WooCommerce loads its texts in the switched locale.
			if ( false === has_filter( 'plugin_locale', 'get_locale' ) ) {
				add_filter( 'plugin_locale', 'get_locale' );
				$plugin_locale = true;
			}
			WC()->load_plugin_textdomain();
		}
		Context::switch_to( $lang );
		$state = array(
			'lang'          => $lang,
			'switched'      => $switched,
			'plugin_locale' => $plugin_locale,
			'settings'      => $email->settings,
			'site_title'    => isset( $email->placeholders['{site_title}'] ) ? $email->placeholders['{site_title}'] : null,
		);
		self::read_settings( $email );
		return $state;
	}

	/**
	 * Undo switch_to(), in reverse order.
	 */
	private static function switch_back( \WC_Email $email, array $state ): void {
		Context::switch_to( null );
		if ( $state['switched'] ) {
			restore_previous_locale();
			if ( $state['plugin_locale'] ) {
				remove_filter( 'plugin_locale', 'get_locale' );
			}
			WC()->load_plugin_textdomain();
		}
		Gettext::force( false );
		// What the email held before, as it was (not read again: its id may have changed meanwhile).
		$email->settings = $state['settings'];
		if ( null !== $state['site_title'] ) {
			$email->placeholders['{site_title}'] = $state['site_title'];
		}
	}

	/**
	 * The email read its settings and the site title when it was built: read them again in the
	 * current language (the translated admin texts, §5.13). Settings only when their option exists
	 * (otherwise the email keeps what it holds, e.g. its defaults).
	 */
	private static function read_settings( \WC_Email $email ): void {
		$hash = spl_object_hash( $email );
		if ( ! isset( self::$option_keys[ $hash ] ) ) {
			self::$option_keys[ $hash ] = $email->get_option_key();
		}
		$settings = get_option( self::$option_keys[ $hash ] );
		if ( is_array( $settings ) ) {
			$email->settings = $settings;
		}
		if ( isset( $email->placeholders['{site_title}'] ) ) {
			$email->placeholders['{site_title}'] = $email->get_blogname();
		}
	}

	/**
	 * What the email being set up is about, from the arguments of its trigger() call (which
	 * called setup_locale() before reading them): the order (WC_Order, an order id, or a
	 * customer note's array( 'order_id' => ... )), or for account emails the user (id or login).
	 * False when the trigger gives neither.
	 *
	 * @return \WC_Order|\WP_User|false
	 */
	private static function trigger_object( \WC_Email $email ) {
		$args = null;
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- reads the caller's arguments, no output.
		foreach ( debug_backtrace( DEBUG_BACKTRACE_PROVIDE_OBJECT, 10 ) as $frame ) {
			if ( isset( $frame['function'], $frame['object'] ) && 'trigger' === $frame['function'] && $frame['object'] === $email ) {
				$args = isset( $frame['args'] ) ? array_values( (array) $frame['args'] ) : array();
				break;
			}
		}
		if ( null === $args || array() === $args ) {
			return false;
		}
		$first = $args[0];
		if ( in_array( $email->id, self::ACCOUNT_EMAILS, true ) ) {
			if ( $first instanceof \WP_User ) {
				$user = $first;
			} elseif ( 'customer_reset_password' === $email->id ) {
				// trigger( $user_login, $reset_key ): a login may be all digits.
				$user = is_scalar( $first ) && '' !== (string) $first ? get_user_by( 'login', (string) $first ) : false;
			} else {
				// trigger( $user_id, ... ).
				$user = is_numeric( $first ) ? get_user_by( 'id', (int) $first ) : false;
			}
			return $user instanceof \WP_User ? $user : false;
		}
		foreach ( $args as $arg ) {
			if ( $arg instanceof \WC_Order ) {
				return $arg;
			}
		}
		$id = is_array( $first ) && isset( $first['order_id'] ) ? $first['order_id'] : $first;
		if ( ! is_numeric( $id ) || (int) $id <= 0 ) {
			return false;
		}
		$order = wc_get_order( (int) $id );
		return $order instanceof \WC_Order ? $order : false;
	}

	/**
	 * Admin emails: the profile language of the first recipient that has one, else the default.
	 */
	private static function admin_language( \WC_Email $email ): string {
		foreach ( array_map( 'trim', explode( ',', (string) $email->get_recipient() ) ) as $address ) {
			if ( ! is_email( $address ) ) {
				continue;
			}
			$user = get_user_by( 'email', $address );
			$lang = $user instanceof \WP_User ? self::user_language( (int) $user->ID ) : null;
			if ( null !== $lang ) {
				return $lang;
			}
		}
		return devorba_default_language();
	}

	/**
	 * The active language of a user's profile locale (exact locale, else the language part of
	 * it), null when the profile has none or it is not an active language.
	 */
	private static function user_language( int $user_id ): ?string {
		$locale = $user_id > 0 ? (string) get_user_meta( $user_id, 'locale', true ) : '';
		if ( '' === $locale ) {
			return null;
		}
		$codes = (array) Settings::get()['languages'];
		foreach ( $codes as $code ) {
			$language = Languages::get( (string) $code );
			if ( null !== $language && $language['locale'] === $locale ) {
				return (string) $code;
			}
		}
		$prefix = strtolower( (string) strtok( $locale, '_' ) );
		return in_array( $prefix, $codes, true ) ? $prefix : null;
	}
}
