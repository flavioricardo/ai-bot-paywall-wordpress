<?php
/**
 * Admin screens: dashboard, rules, settings and diagnostics.
 *
 * @package Botfare
 */

namespace Botfare;

defined( 'ABSPATH' ) || exit;

final class Admin {

	const SLUG = 'botfare';

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'on_admin_init' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( FILE ), array( __CLASS__, 'action_links' ) );
	}

	public static function on_admin_init(): void {
		Store::maybe_upgrade();
		// Network activation runs only for the main site: finish setup on each site.
		if ( ! wp_next_scheduled( CRON_HOOK ) ) {
			setup_site();
		}
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content(
				'Botfare',
				'<p>' . esc_html__( 'Botfare counts automated visits per day. It does not store IP addresses or User-Agent strings, and it does not record human visitors. When a client pays through x402, its public wallet address and transaction hash are stored as a payment record.', 'botfare-ai-bot-paywall' ) . '</p>'
			);
		}
	}

	public static function menu(): void {
		add_menu_page(
			'Botfare',
			'Botfare',
			'manage_options',
			self::SLUG,
			array( __CLASS__, 'render' ),
			'dashicons-shield-alt',
			81
		);
	}

	public static function assets( string $hook ): void {
		if ( 'toplevel_page_' . self::SLUG === $hook ) {
			wp_enqueue_style( 'botfare-admin', plugins_url( 'assets/admin.css', FILE ), array(), VERSION );
		}
	}

	/**
	 * @param string[] $links Plugin action links.
	 * @return string[]
	 */
	public static function action_links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Dashboard', 'botfare-ai-bot-paywall' ) . '</a>' );
		return $links;
	}

	public static function url( string $tab = 'dashboard' ): string {
		return admin_url( 'admin.php?page=' . self::SLUG . '&tab=' . $tab );
	}

	/** @return array<string,string> Tab key to label. */
	private static function tabs(): array {
		return array(
			'dashboard'   => __( 'Dashboard', 'botfare-ai-bot-paywall' ),
			'rules'       => __( 'Rules', 'botfare-ai-bot-paywall' ),
			'settings'    => __( 'Settings', 'botfare-ai-bot-paywall' ),
			'diagnostics' => __( 'Diagnostics', 'botfare-ai-bot-paywall' ),
		);
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification -- Only selects which tab to show.
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'dashboard';
		$tabs = self::tabs();
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'dashboard';
		}

		echo '<div class="wrap botfare"><h1>Botfare</h1>';
		Admin_Actions::print_notices();
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $key => $label ) {
			printf(
				'<a href="%s" class="nav-tab%s">%s</a>',
				esc_url( self::url( $key ) ),
				$key === $tab ? ' nav-tab-active' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';

		call_user_func( array( __CLASS__, 'render_' . $tab ) );
		echo '</div>';
	}

	/** Formats atomic USDC, adding reais when the owner wants them. */
	public static function money( string $atomic ): string {
		$amount   = Rules::from_atomic( $atomic );
		$decimals = ( 0 !== (int) $atomic % 10000 ) ? 6 : 2;
		$text     = 'US$ ' . number_format_i18n( $amount, $decimals );

		$rate = Rates::usd_brl();
		if ( null !== $rate && ! empty( Settings::get()['show_brl'] ) ) {
			$text .= ' (R$ ' . number_format_i18n( $amount * $rate, 2 ) . ')';
		}
		return $text;
	}

	private static function class_label( string $class ): string {
		$labels = array(
			'search'      => __( 'Search engines', 'botfare-ai-bot-paywall' ),
			'social'      => __( 'Link previews', 'botfare-ai-bot-paywall' ),
			'service'     => __( 'Site services', 'botfare-ai-bot-paywall' ),
			'ai_training' => __( 'AI training crawlers', 'botfare-ai-bot-paywall' ),
			'ai_search'   => __( 'AI search crawlers', 'botfare-ai-bot-paywall' ),
			'ai_agent'    => __( 'AI agents acting for a person', 'botfare-ai-bot-paywall' ),
			'seo'         => __( 'SEO tools', 'botfare-ai-bot-paywall' ),
			'script'      => __( 'Scripts and unknown clients', 'botfare-ai-bot-paywall' ),
			'fake'        => __( 'Fake bots', 'botfare-ai-bot-paywall' ),
		);
		return $labels[ $class ] ?? $class;
	}

	/** @param array<string,mixed>|null $entry Catalog entry. */
	private static function bot_name( ?array $entry, string $fallback ): string {
		if ( null === $entry ) {
			return $fallback;
		}
		$generic = array(
			'no_ua'     => __( 'No User-Agent', 'botfare-ai-bot-paywall' ),
			'other_bot' => __( 'Other bot', 'botfare-ai-bot-paywall' ),
			'unknown'   => __( 'Unknown client', 'botfare-ai-bot-paywall' ),
			'payer'     => __( 'Paying client', 'botfare-ai-bot-paywall' ),
		);
		return $generic[ $entry['key'] ] ?? (string) $entry['name'];
	}

	private static function network_label( string $key, string $label ): string {
		return 'base-sepolia' === $key ? __( 'Base Sepolia (test network)', 'botfare-ai-bot-paywall' ) : $label;
	}

	/** Warns when bots arrive through a proxy the owner has not told Botfare about. */
	private static function render_proxy_warning(): void {
		if ( '' !== Settings::get()['client_ip_header'] || (int) get_option( 'botfare_proxy_seen', 0 ) < time() - 7 * DAY_IN_SECONDS ) {
			return;
		}
		echo '<div class="notice notice-warning inline"><p>';
		printf(
			/* translators: %s: link to settings. */
			esc_html__( 'Your site seems to be behind a proxy or CDN, so Botfare cannot check bot addresses. Fake bots show as Unknown, and fake search engines read for free, until you choose the client IP header. %s', 'botfare-ai-bot-paywall' ),
			'<a href="' . esc_url( self::url( 'settings' ) ) . '">' . esc_html__( 'Open settings', 'botfare-ai-bot-paywall' ) . '</a>'
		);
		echo '</p></div>';
	}

	private static function identity_label( string $identity ): string {
		$labels = array(
			Identity::VERIFIED => __( 'Verified', 'botfare-ai-bot-paywall' ),
			Identity::FAKE     => __( 'Fake', 'botfare-ai-bot-paywall' ),
			Identity::UNKNOWN  => __( 'Unknown', 'botfare-ai-bot-paywall' ),
			Identity::CLAIMED  => __( 'Unverifiable', 'botfare-ai-bot-paywall' ),
		);
		return $labels[ $identity ] ?? $identity;
	}

	private static function action_label( string $action ): string {
		$labels = array(
			'allow'  => __( 'Allow', 'botfare-ai-bot-paywall' ),
			'charge' => __( 'Charge', 'botfare-ai-bot-paywall' ),
			'block'  => __( 'Block', 'botfare-ai-bot-paywall' ),
		);
		return $labels[ $action ] ?? $action;
	}

	/* ---------------------------------------------------------------- Dashboard */

	private static function render_dashboard(): void {
		// phpcs:ignore WordPress.Security.NonceVerification -- Only selects a period.
		$days = isset( $_GET['days'] ) ? absint( $_GET['days'] ) : 30;
		$days = in_array( $days, array( 7, 30, 90 ), true ) ? $days : 30;

		$settings = Settings::get();
		$active   = Settings::is_active();
		$totals   = Store::funnel( $days );
		$bots     = Store::bots( $days );

		if ( ! Net::downloads_allowed() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Downloads are off: Botfare fetches no lists, keys or rates until you allow it.', 'botfare-ai-bot-paywall' ) . '</p>';
			self::action_button( 'botfare_refresh_data', __( 'Allow downloads and update now', 'botfare-ai-bot-paywall' ) );
			echo '</div>';
		}

		if ( ! $active ) {
			echo '<div class="notice notice-info inline"><p>';
			printf(
				/* translators: %s: link to settings. */
				esc_html__( 'Monitor mode: bots are counted and nothing is charged or blocked. Numbers below show what would happen. %s', 'botfare-ai-bot-paywall' ),
				'<a href="' . esc_url( self::url( 'settings' ) ) . '">' . esc_html__( 'Change mode', 'botfare-ai-bot-paywall' ) . '</a>'
			);
			echo '</p></div>';
		}

		self::render_proxy_warning();

		echo '<div class="botfare-top"><h2>' . esc_html__( 'Bots and payments', 'botfare-ai-bot-paywall' ) . '</h2><div class="botfare-periods">';
		foreach ( array( 7, 30, 90 ) as $option ) {
			printf(
				'<a href="%s" class="button%s">%s</a> ',
				esc_url( add_query_arg( 'days', $option, self::url() ) ),
				$option === $days ? ' button-primary' : '',
				/* translators: %d: number of days. */
				esc_html( sprintf( __( '%d days', 'botfare-ai-bot-paywall' ), $option ) )
			);
		}
		echo '</div></div>';

		echo '<div class="botfare-grid"><div class="botfare-box"><h3>' . esc_html__( 'From bot to payment', 'botfare-ai-bot-paywall' ) . '</h3>';
		$max   = max( 1, $totals['hits'] );
		$steps = array(
			array( __( 'Bot visits', 'botfare-ai-bot-paywall' ), $totals['hits'] ),
			$active
				? array( __( '402 responses', 'botfare-ai-bot-paywall' ), $totals['challenged'] )
				: array( __( 'Would receive a 402', 'botfare-ai-bot-paywall' ), $totals['priced'] ),
			array( __( 'Payment attempts', 'botfare-ai-bot-paywall' ), $totals['attempts'] ),
			array( __( 'Payments completed', 'botfare-ai-bot-paywall' ), $totals['paid'] ),
		);
		foreach ( $steps as $step ) {
			$width = 0 === $step[1] ? 0 : max( 1, (int) round( $step[1] / $max * 100 ) );
			printf(
				'<div class="botfare-step"><span>%s</span><span>%s</span></div><div class="botfare-bar" style="width:%d%%"></div>',
				esc_html( $step[0] ),
				esc_html( number_format_i18n( $step[1] ) ),
				(int) $width
			);
		}
		echo '</div><div class="botfare-box">';
		echo '<div class="botfare-big">' . esc_html( self::money( (string) $totals['paid_atomic'] ) ) . '</div>';
		echo '<div class="botfare-sub">' . esc_html__( 'received', 'botfare-ai-bot-paywall' ) . '</div>';
		echo '<div class="botfare-big">' . esc_html( self::money( (string) $totals['priced_atomic'] ) ) . '</div>';
		echo '<div class="botfare-sub">' . esc_html( $active ? __( 'value of charged visits', 'botfare-ai-bot-paywall' ) : __( 'value if charged', 'botfare-ai-bot-paywall' ) ) . '</div>';
		self::render_test_summary();
		echo '</div></div>';

		echo '<div class="botfare-box"><h3>' . esc_html__( 'Who visited', 'botfare-ai-bot-paywall' );
		if ( $totals['fake'] > 0 ) {
			/* translators: %s: number of visits from fake bots. */
			echo ' <span class="botfare-bad">· ' . esc_html( sprintf( __( '%s visits from fake bots', 'botfare-ai-bot-paywall' ), number_format_i18n( $totals['fake'] ) ) ) . '</span>';
		}
		echo '</h3>';

		if ( array() === $bots ) {
			echo '<p>' . esc_html__( 'No bots counted in this period yet. If your site is behind a page cache, check the Diagnostics tab.', 'botfare-ai-bot-paywall' ) . '</p>';
		} else {
			self::render_bot_table( $bots, $settings );
		}
		echo '<p class="description">' . esc_html__( 'The major AI crawlers do not pay per page yet. Each charge stays on record for when they do. Botfare does not promise income from bots.', 'botfare-ai-bot-paywall' ) . '</p></div>';

		self::render_payments();
	}

	private static function render_test_summary(): void {
		$test = Store::last_test();
		if ( null === $test ) {
			echo '<p class="botfare-sub"><a href="' . esc_url( self::url( 'diagnostics' ) ) . '">' . esc_html__( 'No test payment yet', 'botfare-ai-bot-paywall' ) . '</a></p>';
			return;
		}
		echo '<p class="botfare-ok">' . esc_html__( 'Test payment: paid', 'botfare-ai-bot-paywall' ) . '</p>';
		$link = self::tx_link( $test['tx'], $test['network'], __( 'View transaction', 'botfare-ai-bot-paywall' ) );
		if ( '' !== $link ) {
			echo '<p>' . $link . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped in tx_link().
		}
	}

	/** Explorer link for a transaction, or empty when the network has none. */
	private static function tx_link( string $tx, string $network, string $label ): string {
		foreach ( Settings::networks() as $candidate ) {
			if ( $candidate['caip2'] === $network && ! empty( $candidate['explorer'] ) && 1 === preg_match( '/^0x[0-9a-fA-F]+$/', $tx ) ) {
				return '<a href="' . esc_url( $candidate['explorer'] . $tx ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $label ) . '</a>';
			}
		}
		return '';
	}

	/**
	 * @param array<int,array<string,string>> $bots     Rows from Store::bots().
	 * @param array<string,mixed>             $settings Settings.
	 */
	private static function render_bot_table( array $bots, array $settings ): void {
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Bot', 'botfare-ai-bot-paywall' ), __( 'Identity', 'botfare-ai-bot-paywall' ), __( 'Visits', 'botfare-ai-bot-paywall' ), __( 'Rule', 'botfare-ai-bot-paywall' ), __( 'Paid', 'botfare-ai-bot-paywall' ) ) as $heading ) {
			echo '<th>' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $bots as $row ) {
			$name = self::bot_name( Catalog::entry( $row['bot'] ), $row['bot'] );
			$fake = Identity::FAKE === $row['identity'];
			$rule  = Rules::decide(
				array(
					'bot_key'    => $row['bot'],
					'class'      => $row['class'],
					'identity'   => $row['identity'],
					'path'       => '',
					'post_type'  => '',
					'categories' => array(),
				),
				$settings,
				array()
			);
			$free = 'allow' === $rule['action'] && 0 === (int) $row['paid_atomic'];

			printf(
				'<tr><td title="%1$s">%2$s</td><td class="%3$s">%4$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td></tr>',
				esc_attr( self::class_label( $fake ? Catalog::FAKE_CLASS : $row['class'] ) ),
				esc_html( $fake ? '"' . $name . '"' : $name ),
				esc_attr( $fake ? 'botfare-bad' : ( Identity::VERIFIED === $row['identity'] ? 'botfare-ok' : '' ) ),
				esc_html( self::identity_label( $row['identity'] ) ),
				esc_html( number_format_i18n( (int) $row['hits'] ) ),
				esc_html( self::action_label( $rule['action'] ) ),
				esc_html( $free ? __( 'Free', 'botfare-ai-bot-paywall' ) : self::money( $row['paid_atomic'] ) )
			);
		}
		echo '</tbody></table>';
	}

	private static function render_payments(): void {
		$payments = Store::recent_payments( 10 );
		if ( array() === $payments ) {
			return;
		}

		$export = wp_nonce_url( admin_url( 'admin-post.php?action=botfare_export' ), 'botfare_export' );
		echo '<div class="botfare-box"><h3>' . esc_html__( 'Recent payments', 'botfare-ai-bot-paywall' ) . '</h3><table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'When (UTC)', 'botfare-ai-bot-paywall' ), __( 'Status', 'botfare-ai-bot-paywall' ), __( 'Amount', 'botfare-ai-bot-paywall' ), __( 'Page', 'botfare-ai-bot-paywall' ), __( 'Transaction', 'botfare-ai-bot-paywall' ) ) as $heading ) {
			echo '<th>' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		$statuses = array(
			'paid'    => __( 'Paid', 'botfare-ai-bot-paywall' ),
			'pending' => __( 'Pending', 'botfare-ai-bot-paywall' ),
			'failed'  => __( 'Failed', 'botfare-ai-bot-paywall' ),
		);
		foreach ( $payments as $payment ) {
			$status = $statuses[ $payment['status'] ] ?? $payment['status'];
			if ( 'test' === $payment['kind'] ) {
				$status .= ' · ' . __( 'test', 'botfare-ai-bot-paywall' );
			}
			$detail = self::tx_link( $payment['tx'], $payment['network'], __( 'View', 'botfare-ai-bot-paywall' ) );
			printf(
				'<tr><td>%s</td><td>%s</td><td>%s</td><td><code>%s</code></td><td>%s</td></tr>',
				esc_html( $payment['created_at'] ),
				esc_html( $status ),
				esc_html( self::money( $payment['amount_atomic'] ) ),
				esc_html( $payment['path'] ),
				'' !== $detail ? $detail : esc_html( $payment['reason'] ) // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped in tx_link().
			);
		}
		echo '</tbody></table><p><a class="button" href="' . esc_url( $export ) . '">' . esc_html__( 'Export settled payments (CSV)', 'botfare-ai-bot-paywall' ) . '</a></p></div>';
	}

	/* -------------------------------------------------------------------- Rules */

	private static function select_action( string $name, string $current, bool $inherit = false ): void {
		echo '<select name="' . esc_attr( $name ) . '">';
		if ( $inherit ) {
			echo '<option value="">' . esc_html__( 'Follow its group', 'botfare-ai-bot-paywall' ) . '</option>';
		}
		foreach ( Rules::ACTIONS as $action ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $action ), selected( $current, $action, false ), esc_html( self::action_label( $action ) ) );
		}
		echo '</select>';
	}

	private static function price_input( string $name, string $value, string $placeholder ): void {
		printf(
			'<input type="text" inputmode="decimal" class="small-text" name="%s" value="%s" placeholder="%s" aria-label="%s">',
			esc_attr( $name ),
			esc_attr( $value ),
			esc_attr( $placeholder ),
			esc_attr__( 'Price', 'botfare-ai-bot-paywall' )
		);
	}

	private static function render_rules(): void {
		$settings = Settings::get();
		$default  = (string) $settings['default_price'];

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'botfare_save_rules' );
		echo '<input type="hidden" name="action" value="botfare_save_rules">';

		echo '<h2>' . esc_html__( 'Price', 'botfare-ai-bot-paywall' ) . '</h2><table class="form-table"><tr><th><label for="botfare-default-price">' . esc_html__( 'Default price per page', 'botfare-ai-bot-paywall' ) . '</label></th><td>';
		printf( '<input id="botfare-default-price" type="text" inputmode="decimal" class="small-text" name="default_price" value="%s"> ', esc_attr( $default ) );
		echo '<select name="currency" aria-label="' . esc_attr__( 'Currency', 'botfare-ai-bot-paywall' ) . '">';
		foreach ( array( 'USD' => 'US$', 'BRL' => 'R$' ) as $code => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $code ), selected( $settings['currency'], $code, false ), esc_html( $label ) );
		}
		echo '</select><p class="description">' . esc_html__( 'Bots always pay in USDC. A price in reais is converted with the Banco Central PTAX rate of the day, rounded up.', 'botfare-ai-bot-paywall' ) . '</p></td></tr></table>';

		echo '<h2>' . esc_html__( 'What to do with each group', 'botfare-ai-bot-paywall' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Search engines, link previews and site services always pass. Blocking or charging AI search crawlers can remove your site from AI assistants\' answers.', 'botfare-ai-bot-paywall' ) . '</p>';
		echo '<table class="widefat striped botfare-rules"><thead><tr><th>' . esc_html__( 'Group', 'botfare-ai-bot-paywall' ) . '</th><th>' . esc_html__( 'Action', 'botfare-ai-bot-paywall' ) . '</th><th>' . esc_html__( 'Price', 'botfare-ai-bot-paywall' ) . '</th></tr></thead><tbody>';
		foreach ( array_merge( Catalog::POLICY_CLASSES, array( Catalog::FAKE_CLASS ) ) as $class ) {
			$policy = (array) ( $settings['policies'][ $class ] ?? array() );
			echo '<tr><td>' . esc_html( self::class_label( $class ) ) . '</td><td>';
			self::select_action( "policies[{$class}][action]", (string) ( $policy['action'] ?? 'allow' ) );
			echo '</td><td>';
			self::price_input( "policies[{$class}][price]", (string) ( $policy['price'] ?? '' ), $default );
			echo '</td></tr>';
		}
		echo '</tbody></table>';

		echo '<h2>' . esc_html__( 'Rules by content', 'botfare-ai-bot-paywall' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'One rule per line, first match wins. Examples:', 'botfare-ai-bot-paywall' ) . ' <code>path:/premium/ charge 0.05</code> <code>category:news allow</code> <code>type:page block</code></p>';
		echo '<p class="description">' . esc_html__( 'Category and type rules apply to single posts and category pages. The home page, feeds and the REST API can show the same content and follow the group rules, so protect sensitive content with group rules too.', 'botfare-ai-bot-paywall' ) . '</p>';
		echo '<textarea name="content_rules" rows="6" class="large-text code" aria-label="' . esc_attr__( 'Rules by content', 'botfare-ai-bot-paywall' ) . '">' . esc_textarea( (string) $settings['content_rules'] ) . '</textarea>';

		echo '<h2>' . esc_html__( 'Rules by bot', 'botfare-ai-bot-paywall' ) . '</h2><details><summary>' . esc_html__( 'Set a rule for one bot. It overrides the group and content rules.', 'botfare-ai-bot-paywall' ) . '</summary>';
		echo '<table class="widefat striped botfare-rules"><thead><tr><th>' . esc_html__( 'Bot', 'botfare-ai-bot-paywall' ) . '</th><th>' . esc_html__( 'Operator', 'botfare-ai-bot-paywall' ) . '</th><th>' . esc_html__( 'Group', 'botfare-ai-bot-paywall' ) . '</th><th>' . esc_html__( 'Action', 'botfare-ai-bot-paywall' ) . '</th><th>' . esc_html__( 'Price', 'botfare-ai-bot-paywall' ) . '</th></tr></thead><tbody>';
		foreach ( Catalog::bots() as $key => $bot ) {
			if ( 'search' === $bot['class'] ) {
				continue;
			}
			$rule = (array) ( $settings['bot_rules'][ $key ] ?? array() );
			printf( '<tr><td>%s</td><td>%s</td><td>%s</td><td>', esc_html( $bot['name'] ), esc_html( $bot['operator'] ), esc_html( self::class_label( $bot['class'] ) ) );
			self::select_action( "bot_rules[{$key}][action]", (string) ( $rule['action'] ?? '' ), true );
			echo '</td><td>';
			self::price_input( "bot_rules[{$key}][price]", (string) ( $rule['price'] ?? '' ), $default );
			echo '</td></tr>';
		}
		echo '</tbody></table></details>';

		submit_button( __( 'Save rules', 'botfare-ai-bot-paywall' ) );
		echo '</form>';
	}

	/* ----------------------------------------------------------------- Settings */

	private static function render_settings(): void {
		$settings = Settings::get();

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'botfare_save_settings' );
		echo '<input type="hidden" name="action" value="botfare_save_settings"><table class="form-table">';

		echo '<tr><th>' . esc_html__( 'Mode', 'botfare-ai-bot-paywall' ) . '</th><td><fieldset>';
		foreach (
			array(
				'monitor' => __( 'Monitor: count bots, change nothing for anyone.', 'botfare-ai-bot-paywall' ),
				'active'  => __( 'Active: apply the rules, charging and blocking bots.', 'botfare-ai-bot-paywall' ),
			) as $mode => $label
		) {
			printf( '<label><input type="radio" name="mode" value="%s"%s> %s</label><br>', esc_attr( $mode ), checked( $settings['mode'], $mode, false ), esc_html( $label ) );
		}
		printf(
			'<p><label><input type="checkbox" name="ack_ai" value="1"%s> %s</label></p>',
			checked( ! empty( $settings['ack_ai'] ), true, false ),
			esc_html__( 'I understand that crawlers that do not pay stop receiving my content. Major AI crawlers do not pay yet, so charging them can reduce how often AI assistants cite my site. Active mode needs this confirmation.', 'botfare-ai-bot-paywall' )
		);
		echo '</fieldset></td></tr>';

		echo '<tr><th><label for="botfare-wallet">' . esc_html__( 'Your wallet', 'botfare-ai-bot-paywall' ) . '</label></th><td>';
		printf( '<input id="botfare-wallet" type="text" class="regular-text code" name="wallet" value="%s" placeholder="0x..." autocomplete="off" spellcheck="false">', esc_attr( $settings['wallet'] ) );
		echo '<p class="description">' . esc_html__( 'Public address that receives USDC directly. Botfare never holds funds. Never paste a private key or seed phrase here.', 'botfare-ai-bot-paywall' ) . '</p></td></tr>';

		echo '<tr><th><label for="botfare-network">' . esc_html__( 'Network', 'botfare-ai-bot-paywall' ) . '</label></th><td><select id="botfare-network" name="network">';
		foreach ( Settings::networks() as $key => $network ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $key ), selected( $settings['network'], $key, false ), esc_html( self::network_label( $key, $network['label'] ) ) );
		}
		echo '</select></td></tr>';

		echo '<tr><th><label for="botfare-facilitator">' . esc_html__( 'Facilitator', 'botfare-ai-bot-paywall' ) . '</label></th><td>';
		printf( '<input id="botfare-facilitator" type="url" class="regular-text code" name="facilitator" value="%s">', esc_attr( $settings['facilitator'] ) );
		echo '<p class="description">' . esc_html__( 'Service that verifies payments and sends them to the blockchain. It cannot change the amount or the recipient. Contacted only when a client presents a payment.', 'botfare-ai-bot-paywall' ) . '</p></td></tr>';

		echo '<tr><th><label for="botfare-contact">' . esc_html__( 'Licensing contact', 'botfare-ai-bot-paywall' ) . '</label></th><td>';
		printf( '<input id="botfare-contact" type="text" class="regular-text" name="contact" value="%s">', esc_attr( $settings['contact'] ) );
		echo '<p class="description">' . esc_html__( 'Optional. Email or URL included in 402 responses, so companies that prefer a license can reach you.', 'botfare-ai-bot-paywall' ) . '</p></td></tr>';

		echo '<tr><th><label for="botfare-ip">' . esc_html__( 'Client IP header', 'botfare-ai-bot-paywall' ) . '</label></th><td><select id="botfare-ip" name="client_ip_header"><option value="">' . esc_html__( 'Not chosen yet', 'botfare-ai-bot-paywall' ) . '</option>';
		printf( '<option value="%s"%s>%s</option>', esc_attr( Net::DIRECT ), selected( $settings['client_ip_header'], Net::DIRECT, false ), esc_html__( 'None: no proxy or CDN in front of this site', 'botfare-ai-bot-paywall' ) );
		foreach ( array_keys( Net::CLIENT_IP_HEADERS ) as $header ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $header ), selected( $settings['client_ip_header'], $header, false ), esc_html( $header ) );
		}
		echo '</select><p class="description">' . esc_html__( 'Choose one only if your site is behind a proxy or CDN that sets this header. Otherwise bots could fake their address.', 'botfare-ai-bot-paywall' ) . '</p></td></tr>';

		echo '<tr><th>' . esc_html__( 'Page cache', 'botfare-ai-bot-paywall' ) . '</th><td>';
		printf( '<label><input type="checkbox" name="cache_bypass" value="1"%s> %s</label>', checked( ! empty( $settings['cache_bypass'] ), true, false ), esc_html__( 'Send known bots past the page cache (WP Rocket and LiteSpeed Cache) so they can be counted and charged.', 'botfare-ai-bot-paywall' ) );
		echo '<p class="description">' . esc_html__( 'Bots then reach PHP, which uses more server resources on sites with heavy crawling. Search engines stay cached.', 'botfare-ai-bot-paywall' ) . '</p></td></tr>';

		echo '<tr><th>' . esc_html__( 'Downloads', 'botfare-ai-bot-paywall' ) . '</th><td>';
		printf( '<label><input type="checkbox" name="downloads" value="1"%s> %s</label>', checked( ! empty( $settings['downloads'] ), true, false ), esc_html__( 'Download public verification data once a day: crawler IP lists and Web Bot Auth keys from OpenAI and Perplexity, and the PTAX rate from Banco Central when reais are used.', 'botfare-ai-bot-paywall' ) );
		echo '<p class="description">' . esc_html__( 'Off until you allow it. Without these files, bots that publish IP lists or signing keys cannot be verified, and prices in reais are not charged.', 'botfare-ai-bot-paywall' ) . '</p></td></tr>';

		echo '<tr><th>' . esc_html__( 'Reais', 'botfare-ai-bot-paywall' ) . '</th><td>';
		printf( '<label><input type="checkbox" name="show_brl" value="1"%s> %s</label>', checked( ! empty( $settings['show_brl'] ), true, false ), esc_html__( 'Also show amounts in reais, using the Banco Central PTAX rate.', 'botfare-ai-bot-paywall' ) );
		echo '</td></tr>';

		echo '<tr><th><label for="botfare-retention">' . esc_html__( 'Keep bot statistics for', 'botfare-ai-bot-paywall' ) . '</label></th><td>';
		printf( '<input id="botfare-retention" type="number" min="30" max="3650" class="small-text" name="retention_days" value="%d"> %s', (int) $settings['retention_days'], esc_html__( 'days', 'botfare-ai-bot-paywall' ) );
		echo '</td></tr></table>';

		submit_button( __( 'Save settings', 'botfare-ai-bot-paywall' ) );
		echo '</form>';
	}

	/* -------------------------------------------------------------- Diagnostics */

	private static function action_button( string $action, string $label, bool $primary = false ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="botfare-inline">';
		wp_nonce_field( $action );
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		submit_button( $label, $primary ? 'primary' : 'secondary', 'submit', false );
		echo '</form>';
	}

	private static function render_diagnostics(): void {
		$settings = Settings::get();

		echo '<div class="botfare-box"><h3>' . esc_html__( 'Page cache', 'botfare-ai-bot-paywall' ) . '</h3>';
		self::render_proxy_warning();
		$detected = Cache_Compat::detected();
		echo '<p>' . esc_html__( 'Detected:', 'botfare-ai-bot-paywall' ) . ' ' . esc_html( array() === $detected ? __( 'none', 'botfare-ai-bot-paywall' ) : implode( ', ', $detected ) ) . '</p>';

		$result = Cache_Compat::last_result();
		if ( null === $result ) {
			echo '<p>' . esc_html__( 'Not tested yet.', 'botfare-ai-bot-paywall' ) . '</p>';
		} elseif ( ! empty( $result['ok'] ) ) {
			echo '<p class="botfare-ok">' . esc_html__( 'Bots are reaching Botfare. They can be counted and charged.', 'botfare-ai-bot-paywall' ) . '</p>';
		} elseif ( empty( $result['reachable'] ) ) {
			echo '<p class="botfare-bad">' . esc_html__( 'The test could not reach this site from the server. Some hosts block these loopback requests, so this says nothing about your cache.', 'botfare-ai-bot-paywall' ) . '</p>';
		} else {
			echo '<p class="botfare-bad">' . esc_html__( 'A cache answered before Botfare ran: bots on cached pages are not counted and do not pay.', 'botfare-ai-bot-paywall' ) . '</p>';
			echo '<p>' . esc_html__( 'Exclude AI bot User-Agents from your cache or CDN, or turn on the page cache option in Settings if you use WP Rocket or LiteSpeed Cache, then test again.', 'botfare-ai-bot-paywall' ) . '</p>';
		}
		if ( null !== $result ) {
			/* translators: 1: URL, 2: date and time. */
			echo '<p class="description">' . esc_html( sprintf( __( 'Tested %1$s on %2$s.', 'botfare-ai-bot-paywall' ), (string) $result['url'], wp_date( 'Y-m-d H:i', (int) $result['time'] ) ) ) . '</p>';
		}
		self::action_button( 'botfare_self_test', __( 'Test now', 'botfare-ai-bot-paywall' ), true );
		echo '</div>';

		echo '<div class="botfare-box"><h3>' . esc_html__( 'Test payment', 'botfare-ai-bot-paywall' ) . '</h3>';
		if ( ! X402::is_address( (string) $settings['wallet'] ) ) {
			echo '<p>' . esc_html__( 'Set your wallet in Settings first.', 'botfare-ai-bot-paywall' ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'Proves the entrance works, in any mode. Pay this private URL with any x402 client, using a wallet of your own. It charges the default price and is recorded apart from real traffic.', 'botfare-ai-bot-paywall' ) . '</p>';
			$url = add_query_arg( 'botfare_test', (string) $settings['test_token'], home_url( '/' ) );
			echo '<p><code>' . esc_html( $url ) . '</code></p>';
			self::action_button( 'botfare_regenerate_token', __( 'Create a new private URL', 'botfare-ai-bot-paywall' ) );
		}
		$test = Store::last_test();
		if ( null !== $test ) {
			echo '<p class="botfare-ok">' . esc_html__( 'Test payment: paid', 'botfare-ai-bot-paywall' ) . ' · ' . esc_html( $test['created_at'] ) . ' UTC</p>';
		}
		echo '</div>';

		echo '<div class="botfare-box"><h3>' . esc_html__( 'Facilitator', 'botfare-ai-bot-paywall' ) . '</h3><p><code>' . esc_html( (string) $settings['facilitator'] ) . '</code></p>';
		$check = get_transient( 'botfare_facilitator_check' );
		if ( is_array( $check ) ) {
			if ( empty( $check['reachable'] ) ) {
				echo '<p class="botfare-bad">' . esc_html__( 'Could not reach the facilitator.', 'botfare-ai-bot-paywall' ) . '</p>';
			} elseif ( ! empty( $check['v2'] ) || ! empty( $check['v1'] ) ) {
				echo '<p class="botfare-ok">' . esc_html__( 'The facilitator supports the selected network.', 'botfare-ai-bot-paywall' ) . '</p>';
			} else {
				echo '<p class="botfare-bad">' . esc_html__( 'The facilitator does not support the selected network.', 'botfare-ai-bot-paywall' ) . '</p>';
			}
		}
		self::action_button( 'botfare_check_facilitator', __( 'Check facilitator', 'botfare-ai-bot-paywall' ) );
		echo '</div>';

		echo '<div class="botfare-box"><h3>' . esc_html__( 'Verification data', 'botfare-ai-bot-paywall' ) . '</h3>';
		$updated = (int) get_option( 'botfare_ranges_updated', 0 );
		$ranges  = get_option( Identity::RANGES_OPTION, array() );
		$lists   = is_array( $ranges ) ? count( $ranges ) : 0;
		$keys    = get_option( Identity::KEYS_OPTION, array() );
		$signers = is_array( $keys ) ? count( $keys ) : 0;
		echo '<ul>';
		/* translators: 1: number of bots, 2: date or "never". */
		echo '<li>' . esc_html( sprintf( __( 'Published IP lists: %1$d bots, updated %2$s', 'botfare-ai-bot-paywall' ), $lists, $updated > 0 ? wp_date( 'Y-m-d H:i', $updated ) : __( 'never', 'botfare-ai-bot-paywall' ) ) ) . '</li>';
		/* translators: %d: number of hosts. */
		echo '<li>' . esc_html( sprintf( __( 'Web Bot Auth keys: %d hosts', 'botfare-ai-bot-paywall' ), $signers ) ) . '</li>';
		$rate = Rates::usd_brl();
		if ( null !== $rate ) {
			/* translators: 1: exchange rate, 2: date. */
			echo '<li>' . esc_html( sprintf( __( 'PTAX: R$ %1$s per US$, from %2$s', 'botfare-ai-bot-paywall' ), number_format_i18n( $rate, 4 ), Rates::date() ) ) . '</li>';
		} elseif ( Rates::needed() ) {
			echo '<li class="botfare-bad">' . esc_html__( 'PTAX rate not available yet. Prices in reais are not charged until it is.', 'botfare-ai-bot-paywall' ) . '</li>';
		}
		echo '</ul>';
		if ( Net::downloads_allowed() ) {
			self::action_button( 'botfare_refresh_data', __( 'Update now', 'botfare-ai-bot-paywall' ) );
		} else {
			echo '<p class="botfare-bad">' . esc_html__( 'Downloads are off: Botfare fetches no lists, keys or rates until you allow it.', 'botfare-ai-bot-paywall' ) . '</p>';
			self::action_button( 'botfare_refresh_data', __( 'Allow downloads and update now', 'botfare-ai-bot-paywall' ) );
		}
		echo '</div>';
	}
}
