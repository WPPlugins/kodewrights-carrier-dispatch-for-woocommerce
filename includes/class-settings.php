<?php
/**
 * The connection to ShipFlow: WooCommerce > Settings > Shipping > ShipFlow.
 *
 * @package ShipFlow\WooCommerce
 */

namespace ShipFlow\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Settings {
	public const OPTION = '_shipflow_settings';

	private const EMPTY = [
		'key'                  => '',
		'sender_id'            => '',
		'sender'               => [],
		'senders'              => [],
		'default_weight_grams' => 1000,
		'complete_on_delivery' => false,
		'carriers'             => [],
		'auto_send'            => '',
		'tenant_id'            => '',
		'tenant_name'          => '',
		'endpoint_id'          => '',
		'secret'               => '',
		'store_id'             => '',
	];

	private const EVENTS = [ 'shipment.status_changed', 'shipment.document_available', 'operation.succeeded', 'operation.failed' ];

	public static function init(): void {
		add_filter( 'woocommerce_get_sections_shipping', static fn( $sections ) => $sections + [ 'shipflow' => 'ShipFlow' ] );
		add_filter(
			'woocommerce_get_settings_shipping',
			static fn( $settings, $section ) => 'shipflow' === $section ? [ [ 'type' => 'shipflow' ] ] : $settings,
			10,
			2
		);
		add_action( 'woocommerce_admin_field_shipflow', [ self::class, 'render' ] );
		add_action( 'woocommerce_settings_save_shipping', [ self::class, 'save' ] );
	}

	public static function url(): string {
		return admin_url( 'admin.php?page=wc-settings&tab=shipping&section=shipflow' );
	}

	public static function get(): array {
		return array_merge( self::EMPTY, (array) get_option( self::OPTION, [] ) );
	}

	public static function client(): Client {
		return new Client( self::get()['key'] );
	}

	/** This site's name at ShipFlow: its address without the scheme. */
	public static function site_id(): string {
		return substr( strtolower( untrailingslashit( preg_replace( '#^https?://#i', '', home_url() ) ) ), 0, 100 );
	}

	/** Whether this site may send shipments. A copy of a connected site may not. */
	public static function ready(): bool {
		$s = self::get();
		return '' !== $s['key'] && [] !== $s['sender'] && self::site_id() === $s['store_id'];
	}

	public static function is_test(): bool {
		return str_starts_with( self::get()['key'], 'sfk_test_' );
	}

	/** Handles the form. */
	public static function save(): void {
		global $current_section;
		if ( 'shipflow' !== $current_section || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		check_admin_referer( 'woocommerce-settings' );
		$field = static fn( string $name ) => sanitize_text_field( wp_unslash( $_POST[ "shipflow_$name" ] ?? '' ) );
		$out   = self::connect(
			[
				'key'                  => $field( 'key' ),
				'sender_id'            => $field( 'sender_id' ),
				'default_weight'       => $field( 'default_weight' ),
				'complete_on_delivery' => '' !== $field( 'complete_on_delivery' ),
				'auto_send'            => $field( 'auto_send' ),
			]
		);
		foreach ( $out['messages'] as $message ) {
			$out['ok'] ? \WC_Admin_Settings::add_message( $message ) : \WC_Admin_Settings::add_error( $message );
		}
	}

	/**
	 * Tests the key and saves the settings when it works.
	 *
	 * @param array $input key ('' keeps the saved one), sender_id, default_weight (kg), complete_on_delivery, auto_send.
	 * @return array{ok: bool, messages: string[]}
	 */
	public static function connect( array $input ): array {
		$old     = self::get();
		$is_copy = self::site_id() !== $old['store_id'];
		$key     = '' !== $input['key'] ? $input['key'] : $old['key'];
		$grams   = (int) round( (float) wc_format_decimal( $input['default_weight'] ) * 1000 );
		if ( '' === $key ) {
			return self::failed( __( 'Enter your ShipFlow API key.', 'kodewrights-carrier-dispatch-for-woocommerce' ) );
		}
		if ( $grams < 1 ) {
			return self::failed( __( 'Enter a default weight above zero.', 'kodewrights-carrier-dispatch-for-woocommerce' ) );
		}

		$client = new Client( $key );
		try {
			$tenant    = $client->request( 'GET', '/v1/tenant' );
			$missing   = [];
			$try       = static function ( string $scope, string $path ) use ( $client, &$missing ): array {
				try {
					return $client->request( 'GET', $path )['data'] ?? [];
				} catch ( Api_Error $e ) {
					if ( 403 === $e->status ) {
						$missing[] = $scope;
					} elseif ( 404 !== $e->status ) {
						throw $e;
					}
					return [];
				}
			};
			$senders   = $try( 'shipments:write', '/v1/sender-addresses' );
			$try( 'shipments:read', '/v1/shipments?limit=1' );
			// No shipment has this ID: 404 means that the key may read documents.
			$try( 'documents:read', '/v1/shipments/00000000-0000-0000-0000-000000000000/documents' );
			$endpoints = $try( 'webhooks:manage', '/v1/settings/webhook-endpoints' );
			if ( $missing ) {
				/* translators: %s: permission names. */
				return self::failed( sprintf( __( 'The API key needs these permissions: %s. Make a new key in ShipFlow with them.', 'kodewrights-carrier-dispatch-for-woocommerce' ), implode( ', ', $missing ) ) );
			}
			if ( ! $senders ) {
				return self::failed( __( 'Your ShipFlow account has no sender address. Add one in ShipFlow, then save again.', 'kodewrights-carrier-dispatch-for-woocommerce' ) );
			}
			// carriers:read is optional: without it, only automatic and bulk send are missing.
			$carriers = array_column( Bulk::choices( $try( '', '/v1/settings/carrier-accounts' ) ), 'name', 'value' );
			$endpoint = self::endpoint( $client, $endpoints, $is_copy ? [ 'endpoint_id' => '', 'secret' => '' ] : $old );
		} catch ( Api_Error $e ) {
			return self::failed( self::explain( $e ) );
		}

		if ( ! $is_copy && '' !== $old['endpoint_id'] && $old['key'] !== $key && $endpoint['endpoint_id'] !== $old['endpoint_id'] ) {
			self::remove_endpoint( $old );
		}

		$sender = array_column( $senders, null, 'id' )[ $input['sender_id'] ] ?? $senders[0];
		$auto   = (string) ( $input['auto_send'] ?? '' );
		$auto   = isset( $carriers[ $auto ] ) ? $auto : '';
		update_option(
			self::OPTION,
			[
				'key'                  => $key,
				'sender_id'            => $sender['id'],
				'sender'               => $sender,
				'senders'              => array_column( $senders, 'label', 'id' ),
				'default_weight_grams' => $grams,
				'complete_on_delivery' => (bool) $input['complete_on_delivery'],
				'carriers'             => $carriers,
				'auto_send'            => $auto,
				'tenant_id'            => (string) ( $tenant['id'] ?? '' ),
				'tenant_name'          => (string) ( $tenant['name'] ?? '' ),
				'endpoint_id'          => $endpoint['endpoint_id'],
				'secret'               => $endpoint['secret'],
				'store_id'             => self::site_id(),
			],
			false
		);
		/* translators: %s: the ShipFlow account's name. */
		$messages = [ sprintf( __( 'Connected to ShipFlow: %s.', 'kodewrights-carrier-dispatch-for-woocommerce' ), $tenant['name'] ?? '' ) ];
		if ( '' === $auto && '' !== (string) ( $input['auto_send'] ?? '' ) ) {
			$messages[] = __( 'The carrier for automatic send is no longer offered. Automatic send is off.', 'kodewrights-carrier-dispatch-for-woocommerce' );
		}
		if ( '' === $endpoint['endpoint_id'] ) {
			$messages[] = __( 'ShipFlow cannot send updates to this site, so the status is checked every hour. Updates at once need a public https address.', 'kodewrights-carrier-dispatch-for-woocommerce' );
		}
		return [ 'ok' => true, 'messages' => $messages ];
	}

	/** Deletes the site's webhook endpoint; a failure only leaves it unused. */
	public static function remove_endpoint( array $settings ): void {
		try {
			( new Client( $settings['key'] ) )->request( 'DELETE', '/v1/settings/webhook-endpoints/' . $settings['endpoint_id'] );
		} catch ( Api_Error $e ) {
			unset( $e );
		}
	}

	/** An API error in the merchant's words. An unknown code is shown as it is. */
	public static function explain( Api_Error $e ): string {
		if ( 401 === $e->status ) {
			return __( 'ShipFlow refused the API key.', 'kodewrights-carrier-dispatch-for-woocommerce' );
		}
		if ( 0 === $e->status || 429 === $e->status || $e->status >= 500 ) {
			return __( 'ShipFlow did not answer. Try again in a minute.', 'kodewrights-carrier-dispatch-for-woocommerce' );
		}
		return trim( $e->getMessage() . " ({$e->error_code})" );
	}

	/**
	 * Keeps this site's one webhook endpoint. Creating one is not idempotent,
	 * so others with this exact address are leftovers of a lost answer.
	 */
	private static function endpoint( Client $client, array $existing, array $old ): array {
		$url  = rest_url( 'shipflow/v1/events' );
		$keep = false;
		foreach ( $existing as $endpoint ) {
			if ( $endpoint['url'] !== $url ) {
				// Ours, at the address the site had before: ShipFlow would keep calling a dead address.
				if ( $endpoint['id'] === $old['endpoint_id'] ) {
					$client->request( 'DELETE', '/v1/settings/webhook-endpoints/' . $endpoint['id'] );
				}
				continue;
			}
			$path = '/v1/settings/webhook-endpoints/' . $endpoint['id'];
			if ( $endpoint['id'] !== $old['endpoint_id'] || '' === $old['secret'] ) {
				$client->request( 'DELETE', $path );
				continue;
			}
			$keep = true;
			if ( 'active' !== $endpoint['state'] ) {
				$client->request( 'PATCH', $path, [ 'state' => 'active' ] );
			}
		}
		if ( $keep ) {
			return $old;
		}
		try {
			$made = $client->request( 'POST', '/v1/settings/webhook-endpoints', [ 'url' => $url, 'event_types' => self::EVENTS ] );
			return [ 'endpoint_id' => $made['id'], 'secret' => $made['secret'] ];
		} catch ( Api_Error $e ) {
			if ( ! in_array( $e->error_code, [ 'invalid_webhook_url', 'webhook_endpoint_limit' ], true ) ) {
				throw $e;
			}
			return [ 'endpoint_id' => '', 'secret' => '' ];
		}
	}

	private static function failed( string $message ): array {
		return [ 'ok' => false, 'messages' => [ $message ] ];
	}

	public static function render(): void {
		$s       = self::get();
		$is_copy = '' !== $s['key'] && self::site_id() !== $s['store_id'];
		?>
		<h2>ShipFlow</h2>
		<?php if ( $is_copy ) : ?>
			<div class="notice notice-warning inline"><p><?php esc_html_e( 'This looks like a copy of another store, so it cannot send shipments. Save to connect it.', 'kodewrights-carrier-dispatch-for-woocommerce' ); ?></p></div>
		<?php elseif ( self::ready() ) : ?>
			<p>
				<?php
				/* translators: %s: the ShipFlow account's name. */
				printf( esc_html__( 'Connected to: %s', 'kodewrights-carrier-dispatch-for-woocommerce' ), '<strong>' . esc_html( $s['tenant_name'] ) . '</strong>' );
				?>
				<?php if ( self::is_test() ) : ?>
					<mark><?php esc_html_e( 'Test mode: no real shipments', 'kodewrights-carrier-dispatch-for-woocommerce' ); ?></mark>
				<?php endif; ?>
			</p>
		<?php endif; ?>
		<table class="form-table">
			<tr>
				<th scope="row"><label for="shipflow_key"><?php esc_html_e( 'API key', 'kodewrights-carrier-dispatch-for-woocommerce' ); ?></label></th>
				<td>
					<input type="password" id="shipflow_key" name="shipflow_key" class="regular-text" autocomplete="off" dir="ltr"
						placeholder="<?php echo esc_attr( '' !== $s['key'] ? __( 'Saved. Leave empty to keep it.', 'kodewrights-carrier-dispatch-for-woocommerce' ) : '' ); ?>">
					<p class="description">
						<?php esc_html_e( 'Make it in ShipFlow, in Settings > API keys, with these permissions:', 'kodewrights-carrier-dispatch-for-woocommerce' ); ?>
						<code>shipments:read</code> <code>shipments:write</code> <code>documents:read</code> <code>webhooks:manage</code>
						<br><?php esc_html_e( 'Add carriers:read to send many orders at once from the orders list.', 'kodewrights-carrier-dispatch-for-woocommerce' ); ?>
					</p>
				</td>
			</tr>
			<?php if ( $s['senders'] ) : ?>
			<tr>
				<th scope="row"><label for="shipflow_sender_id"><?php esc_html_e( 'Sender address', 'kodewrights-carrier-dispatch-for-woocommerce' ); ?></label></th>
				<td>
					<select id="shipflow_sender_id" name="shipflow_sender_id">
						<?php foreach ( $s['senders'] as $id => $label ) : ?>
							<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $id, $s['sender_id'] ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'Addresses come from ShipFlow. After changing one there, save here again.', 'kodewrights-carrier-dispatch-for-woocommerce' ); ?></p>
				</td>
			</tr>
			<?php endif; ?>
			<tr>
				<th scope="row"><label for="shipflow_default_weight"><?php esc_html_e( 'Default weight (kg)', 'kodewrights-carrier-dispatch-for-woocommerce' ); ?></label></th>
				<td>
					<input type="number" id="shipflow_default_weight" name="shipflow_default_weight" class="small-text" min="0.001" step="0.001"
						value="<?php echo esc_attr( (string) ( $s['default_weight_grams'] / 1000 ) ); ?>">
					<p class="description"><?php esc_html_e( 'Used when the products have no weight.', 'kodewrights-carrier-dispatch-for-woocommerce' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'When delivered', 'kodewrights-carrier-dispatch-for-woocommerce' ); ?></th>
				<td><label><input type="checkbox" name="shipflow_complete_on_delivery" value="1" <?php checked( $s['complete_on_delivery'] ); ?>>
					<?php esc_html_e( 'Mark the order Completed', 'kodewrights-carrier-dispatch-for-woocommerce' ); ?></label></td>
			</tr>
			<tr>
				<th scope="row">
					<?php if ( $s['carriers'] ) : ?>
						<label for="shipflow_auto_send"><?php esc_html_e( 'Automatic send', 'kodewrights-carrier-dispatch-for-woocommerce' ); ?></label>
					<?php else : ?>
						<?php esc_html_e( 'Automatic send', 'kodewrights-carrier-dispatch-for-woocommerce' ); ?>
					<?php endif; ?>
				</th>
				<td>
					<?php if ( $s['carriers'] ) : ?>
						<select id="shipflow_auto_send" name="shipflow_auto_send">
							<option value=""><?php esc_html_e( 'Off', 'kodewrights-carrier-dispatch-for-woocommerce' ); ?></option>
							<?php foreach ( $s['carriers'] as $value => $name ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $value, $s['auto_send'] ); ?>><?php echo esc_html( $name ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'When an order becomes Processing, it is sent with this carrier.', 'kodewrights-carrier-dispatch-for-woocommerce' ); ?></p>
					<?php else : ?>
						<p class="description"><?php esc_html_e( 'Add carriers:read to the API key to send orders automatically.', 'kodewrights-carrier-dispatch-for-woocommerce' ); ?></p>
					<?php endif; ?>
				</td>
			</tr>
		</table>
		<?php
		// WooCommerce enables the button after a change, but saving unchanged settings tests the connection again.
		wp_add_inline_script( 'woocommerce_settings', "window.addEventListener( 'load', () => document.querySelector( '.woocommerce-save-button' )?.removeAttribute( 'disabled' ) );" );
	}
}
