<?php
/**
 * The page under Settings where rooms are connected.
 */

namespace Inline\WaitingRoom;

defined( 'ABSPATH' ) || exit;

final class Settings {

	const PAGE = 'inline-waiting-room';
	const MAY  = 'manage_options';

	public static function start(): void {
		add_action( 'admin_menu', array( self::class, 'add_page' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'add_files' ) );
		add_action( 'admin_post_inline_wr_connect', array( self::class, 'connect' ) );
		add_action( 'admin_post_inline_wr_save', array( self::class, 'save' ) );
		add_action( 'admin_post_inline_wr_disconnect', array( self::class, 'disconnect' ) );
		// Only while files are added, because WooCommerce also puts its help and footer on its own screens.
		add_action( 'admin_enqueue_scripts', array( self::class, 'ask_woocommerce' ), 1 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'thank_woocommerce' ), 100 );
		add_filter( 'plugin_action_links_' . plugin_basename( FILE ), array( self::class, 'add_link' ) );
	}

	public static function add_page(): void {
		add_options_page( __( 'Inline waiting rooms', 'inline-waiting-room' ), __( 'Waiting rooms', 'inline-waiting-room' ), self::MAY, self::PAGE, array( self::class, 'show' ) );
	}

	public static function add_link( array $links ): array {
		return array( '<a href="' . esc_url( self::address() ) . '">' . esc_html__( 'Settings', 'inline-waiting-room' ) . '</a>' ) + $links;
	}

	public static function add_files( string $screen ): void {
		if ( 'settings_page_' . self::PAGE !== $screen ) {
			return;
		}
		wp_enqueue_style( 'inline-waiting-room', plugins_url( 'assets/settings.css', FILE ), array(), VERSION );
		wp_enqueue_script( 'inline-waiting-room', plugins_url( 'assets/settings.js', FILE ), array(), VERSION, array( 'in_footer' => true ) );
	}

	/** For its search for products. */
	public static function ask_woocommerce(): void {
		add_filter( 'woocommerce_screen_ids', array( self::class, 'add_screen' ) );
	}

	public static function thank_woocommerce(): void {
		remove_filter( 'woocommerce_screen_ids', array( self::class, 'add_screen' ) );
	}

	public static function add_screen( array $screens ): array {
		$screens[] = 'settings_page_' . self::PAGE;
		return $screens;
	}

	/* ---------- what the forms do ---------- */

	public static function connect(): void {
		self::check( 'inline_wr_connect' );
		// phpcs:ignore WordPress.Security.NonceVerification -- Checked in check().
		$room = Rooms::from_code( sanitize_text_field( wp_unslash( $_POST['code'] ?? '' ) ) );
		if ( ! $room ) {
			self::back( 'wrong_code' );
		}
		if ( ! self::is_this_site( $room['url'] ) ) {
			self::back( 'other_site' );
		}
		$rooms  = Rooms::all();
		$covers = Rooms::for_address( $room['url'] );
		// Connected before: a new code replaces the old one, and what it protects stays.
		$known = array_diff_key( $rooms[ $room['room'] ] ?? array(), $room );
		unset( $room['url'] );
		$rooms[ $room['room'] ] = $room + ( $room['shield'] ? array( 'covers' => 'site' ) : $known ) + $covers;
		Rooms::save( $rooms );
		self::back( 'connected' );
	}

	public static function save(): void {
		self::check( 'inline_wr_save' );
		$rooms = Rooms::all();
		// phpcs:disable WordPress.Security.NonceVerification -- Checked in check().
		$id = sanitize_key( $_POST['room'] ?? '' );
		if ( ! isset( $rooms[ $id ] ) || $rooms[ $id ]['shield'] ) {
			self::back( 'gone' );
		}
		$covers = sanitize_key( $_POST['covers'] ?? '' );
		$change = array( 'once' => ! empty( $_POST['once'] ) );
		if ( 'site' === $covers ) {
			$change += array( 'covers' => 'site' );
		} elseif ( 'page' === $covers ) {
			$path = trim( sanitize_text_field( wp_unslash( $_POST['path'] ?? '' ) ) );
			if ( '' === $path || '/' === $path ) {
				self::back( 'no_page' );
			}
			// They may paste the whole address.
			$url = preg_match( '#^https?://#i', $path ) ? $path : self::home() . '/' . ltrim( $path, '/' );
			if ( ! self::is_this_site( $url ) ) {
				self::back( 'other_site' );
			}
			$change += array(
				'covers' => 'page',
				'path'   => Rooms::path_of( $url ),
				'post'   => url_to_postid( $url ),
			);
		} elseif ( Shop::is_here() && in_array( $covers, array( 'products', 'categories' ), true ) ) {
			$ids = array_values( array_unique( array_filter( array_map( 'absint', (array) wp_unslash( $_POST[ $covers ] ?? array() ) ) ) ) );
			if ( ! $ids ) {
				self::back( 'none_chosen' );
			}
			$change += array(
				'covers' => $covers,
				'ids'    => $ids,
			);
		} else {
			self::back( 'gone' );
		}
		// phpcs:enable
		$rooms[ $id ] = $change + $rooms[ $id ];
		Rooms::save( $rooms );
		self::back( 'saved' );
	}

	public static function disconnect(): void {
		self::check( 'inline_wr_disconnect' );
		$rooms = Rooms::all();
		unset( $rooms[ sanitize_key( $_POST['room'] ?? '' ) ] ); // phpcs:ignore WordPress.Security.NonceVerification -- Checked in check().
		Rooms::save( $rooms );
		self::back( 'disconnected' );
	}

	private static function check( string $form ): void {
		if ( ! current_user_can( self::MAY ) ) {
			wp_die( esc_html__( 'You can\'t change this.', 'inline-waiting-room' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $form );
	}

	private static function back( string $said ): void {
		wp_safe_redirect( self::address( $said ) );
		exit;
	}

	private static function address( string $said = '' ): string {
		return add_query_arg( array_filter( array(
			'page' => self::PAGE,
			'said' => $said,
		) ), admin_url( 'options-general.php' ) );
	}

	private static function home(): string {
		$home = wp_parse_url( home_url() );
		return $home['scheme'] . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
	}

	/** www. or not is the same site. */
	private static function is_this_site( string $url ): bool {
		$host = static function ( $address ) {
			return preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( $address, PHP_URL_HOST ) ) );
		};
		return $host( $url ) === $host( home_url() );
	}

	/* ---------- the page ---------- */

	private static function said(): array {
		return array(
			'connected'    => array( 'success', __( 'Your waiting room is connected. Check below what it protects.', 'inline-waiting-room' ) ),
			'saved'        => array( 'success', __( 'Saved.', 'inline-waiting-room' ) ),
			'disconnected' => array( 'success', __( 'Disconnected. Nobody is sent to that waiting room from here now.', 'inline-waiting-room' ) ),
			'wrong_code'   => array( 'error', __( 'That code isn\'t complete. Copy it again from Inline.', 'inline-waiting-room' ) ),
			/* translators: %s: the address of this site */
			'other_site'   => array( 'error', sprintf( __( 'That is for another site. Here you can protect pages on %s.', 'inline-waiting-room' ), (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) ),
			'no_page'      => array( 'error', __( 'Enter the page to protect, or choose the whole site.', 'inline-waiting-room' ) ),
			'none_chosen'  => array( 'error', __( 'Choose what to protect first.', 'inline-waiting-room' ) ),
			'gone'         => array( 'error', __( 'That didn\'t work. Try again.', 'inline-waiting-room' ) ),
		);
	}

	public static function show(): void {
		$rooms = Rooms::all();
		// phpcs:ignore WordPress.Security.NonceVerification -- Only chooses which message to show.
		$said = self::said()[ sanitize_key( $_GET['said'] ?? '' ) ] ?? null;
		?>
		<div class="wrap inline-wr">
			<h1><img src="<?php echo esc_url( plugins_url( 'assets/icon.svg', FILE ) ); ?>" alt="" width="32" height="32"> <?php esc_html_e( 'Inline waiting rooms', 'inline-waiting-room' ); ?></h1>
			<?php if ( $said ) : ?>
				<div class="notice notice-<?php echo esc_attr( $said[0] ); ?> is-dismissible"><p><?php echo esc_html( $said[1] ); ?></p></div>
			<?php endif; ?>
			<?php if ( 'https' !== wp_parse_url( home_url(), PHP_URL_SCHEME ) ) : ?>
				<div class="notice notice-warning"><p><?php esc_html_e( 'Your site address starts with http. A waiting room needs https, or people can\'t keep their pass. Change it under Settings, General.', 'inline-waiting-room' ); ?></p></div>
			<?php endif; ?>
			<?php array_map( array( self::class, 'show_room' ), $rooms ); ?>
			<form class="inline-wr-card" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="inline_wr_connect">
				<?php wp_nonce_field( 'inline_wr_connect' ); ?>
				<h2><?php echo $rooms ? esc_html__( 'Connect another waiting room', 'inline-waiting-room' ) : esc_html__( 'Connect your waiting room', 'inline-waiting-room' ); ?></h2>
				<p>
					<?php
					echo wp_kses(
						sprintf(
							/* translators: %s: a link to Inline */
							__( 'In %s, open your waiting room and then Connect your site. Choose WordPress and copy the code.', 'inline-waiting-room' ),
							'<a href="https://useinline.app/overview" target="_blank" rel="noopener">Inline</a>'
						),
						array( 'a' => array( 'href' => true, 'target' => true, 'rel' => true ) )
					);
					?>
				</p>
				<label for="inline-wr-code"><?php esc_html_e( 'Code from Inline', 'inline-waiting-room' ); ?></label>
				<input id="inline-wr-code" name="code" type="password" required autocomplete="off" spellcheck="false" placeholder="inline-wp-…">
				<p class="inline-wr-hint"><?php esc_html_e( 'Anyone who has the code can skip the line, so keep it to yourself.', 'inline-waiting-room' ); ?></p>
				<button class="button button-primary"><?php esc_html_e( 'Connect', 'inline-waiting-room' ); ?></button>
			</form>
		</div>
		<?php
	}

	/** Its name and whether it is on, as every visitor can see them. */
	private static function state_of( string $id ): array {
		$known = json_decode( Rooms::call( Rooms::queue() . "/r/$id/status", 3 ), true );
		$words = array(
			'draft'  => __( 'Draft', 'inline-waiting-room' ),
			'lobby'  => __( 'Lobby open', 'inline-waiting-room' ),
			'open'   => __( 'On', 'inline-waiting-room' ),
			'paused' => __( 'Paused', 'inline-waiting-room' ),
			'ended'  => __( 'Off', 'inline-waiting-room' ),
		);
		$status = $known['status'] ?? '';
		return array( $known['name'] ?? $id, $status, $words[ $status ] ?? __( 'We can\'t reach it now', 'inline-waiting-room' ) );
	}

	private static function show_room( array $room ): void {
		$id                              = $room['room'];
		list( $name, $status, $in_words ) = self::state_of( $id );
		$ways                            = array( 'page' => __( 'One page and everything below it', 'inline-waiting-room' ) )
			+ ( Shop::is_here() ? array(
				'products'   => __( 'Products', 'inline-waiting-room' ),
				'categories' => __( 'Product categories', 'inline-waiting-room' ),
			) : array() )
			+ array( 'site' => __( 'The whole site', 'inline-waiting-room' ) );
		?>
		<section class="inline-wr-card" aria-labelledby="inline-wr-<?php echo esc_attr( $id ); ?>">
			<header>
				<h2 id="inline-wr-<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $name ); ?></h2>
				<span class="inline-wr-status is-<?php echo esc_attr( $status ? $status : 'unknown' ); ?>"><?php echo esc_html( $in_words ); ?></span>
				<a href="<?php echo esc_url( "https://useinline.app/overview/$id" ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open in Inline', 'inline-waiting-room' ); ?></a>
			</header>
			<?php if ( $room['shield'] ) : ?>
				<p><?php esc_html_e( 'This is a Shield. It covers the whole site, and people only wait when the site is slow or down.', 'inline-waiting-room' ); ?></p>
			<?php else : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="inline_wr_save">
					<input type="hidden" name="room" value="<?php echo esc_attr( $id ); ?>">
					<?php wp_nonce_field( 'inline_wr_save' ); ?>
					<fieldset>
						<legend><?php esc_html_e( 'What it protects', 'inline-waiting-room' ); ?></legend>
						<?php foreach ( $ways as $way => $label ) : ?>
							<div class="inline-wr-way">
								<label><input type="radio" name="covers" value="<?php echo esc_attr( $way ); ?>" <?php checked( $room['covers'], $way ); ?>> <?php echo esc_html( $label ); ?></label>
								<?php self::show_choice( $way, $room ); ?>
							</div>
						<?php endforeach; ?>
					</fieldset>
					<?php if ( Shop::is_here() ) : ?>
						<label class="inline-wr-once"><input type="checkbox" name="once" value="1" <?php checked( $room['once'] ); ?>> <?php esc_html_e( 'One order for each place in line', 'inline-waiting-room' ); ?></label>
						<p class="inline-wr-hint"><?php esc_html_e( 'Someone who has ordered has to join the line again before the next order.', 'inline-waiting-room' ); ?></p>
					<?php endif; ?>
					<button class="button button-primary"><?php esc_html_e( 'Save', 'inline-waiting-room' ); ?></button>
				</form>
			<?php endif; ?>
			<button type="button" class="button-link inline-wr-disconnect" data-open="inline-wr-dialog-<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Disconnect', 'inline-waiting-room' ); ?></button>
			<dialog id="inline-wr-dialog-<?php echo esc_attr( $id ); ?>" class="inline-wr-dialog" aria-labelledby="inline-wr-ask-<?php echo esc_attr( $id ); ?>">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="inline_wr_disconnect">
					<input type="hidden" name="room" value="<?php echo esc_attr( $id ); ?>">
					<?php wp_nonce_field( 'inline_wr_disconnect' ); ?>
					<h2 id="inline-wr-ask-<?php echo esc_attr( $id ); ?>">
						<?php
						/* translators: %s: the name of a waiting room */
						echo esc_html( sprintf( __( 'Disconnect %s?', 'inline-waiting-room' ), $name ) );
						?>
					</h2>
					<p><?php esc_html_e( 'Everyone can then open the pages it protects now. The waiting room itself stays in Inline.', 'inline-waiting-room' ); ?></p>
					<button class="button button-primary"><?php esc_html_e( 'Disconnect', 'inline-waiting-room' ); ?></button>
					<button type="button" class="button" data-close><?php esc_html_e( 'Cancel', 'inline-waiting-room' ); ?></button>
				</form>
			</dialog>
		</section>
		<?php
	}

	private static function show_choice( string $way, array $room ): void {
		$ids = $room['covers'] === $way ? $room['ids'] : array();
		if ( 'page' === $way ) {
			?>
			<div class="inline-wr-choice"><input type="text" name="path" value="<?php echo esc_attr( '/' === $room['path'] ? '' : $room['path'] ); ?>" placeholder="/tickets" aria-label="<?php esc_attr_e( 'The page', 'inline-waiting-room' ); ?>" autocapitalize="none" spellcheck="false"></div>
			<?php
		} elseif ( 'products' === $way ) {
			?>
			<div class="inline-wr-choice">
				<select class="wc-product-search" multiple name="products[]" style="width:100%" data-placeholder="<?php esc_attr_e( 'Search for a product', 'inline-waiting-room' ); ?>" data-action="woocommerce_json_search_products" aria-label="<?php esc_attr_e( 'Products', 'inline-waiting-room' ); ?>">
					<?php foreach ( $ids as $id ) : ?>
						<option value="<?php echo esc_attr( $id ); ?>" selected><?php echo esc_html( get_the_title( $id ) ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
			<?php
		} elseif ( 'categories' === $way ) {
			$all = get_terms(
				array(
					'taxonomy'   => 'product_cat',
					'hide_empty' => false,
				)
			);
			?>
			<div class="inline-wr-choice">
				<select class="wc-enhanced-select" multiple name="categories[]" style="width:100%" data-placeholder="<?php esc_attr_e( 'Choose categories', 'inline-waiting-room' ); ?>" aria-label="<?php esc_attr_e( 'Product categories', 'inline-waiting-room' ); ?>">
					<?php foreach ( is_array( $all ) ? $all : array() as $category ) : ?>
						<option value="<?php echo esc_attr( $category->term_id ); ?>" <?php selected( in_array( $category->term_id, $ids, true ) ); ?>><?php echo esc_html( $category->name ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
			<?php
		}
	}
}
