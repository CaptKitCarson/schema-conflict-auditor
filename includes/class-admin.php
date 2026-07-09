<?php
/**
 * Admin — WP admin surface: menu, settings, scan runner, license, merge.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class SCA_Admin {

	public function __construct() {
		add_action( 'admin_menu',                array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts',     array( $this, 'enqueue_assets' ) );
		add_action( 'wp_ajax_sca_run_audit',     array( $this, 'ajax_run_audit' ) );
		add_action( 'wp_ajax_sca_audit_url',     array( $this, 'ajax_audit_url' ) );
		add_action( 'wp_ajax_sca_merge_url',     array( $this, 'ajax_merge_url' ) );
		add_action( 'wp_ajax_sca_license_save',  array( $this, 'ajax_license_save' ) );
		add_action( 'wp_ajax_sca_license_remove',array( $this, 'ajax_license_remove' ) );
		add_action( 'admin_init',                array( $this, 'register_settings' ) );
	}

	public function register_menu() {
		add_management_page(
			__( 'Schema Conflict Auditor', 'schema-conflict-auditor' ),
			__( 'Schema Auditor', 'schema-conflict-auditor' ),
			'manage_options',
			'schema-conflict-auditor',
			array( $this, 'render_page' )
		);
	}

	public function register_settings() {
		register_setting( 'sca_settings_group', 'sca_settings', array(
			'type'              => 'array',
			'sanitize_callback' => array( $this, 'sanitize_settings' ),
			'default'           => array(
				'sample_size'      => 10,
				'include_home'     => 1,
				'include_posts'    => 1,
				'include_pages'    => 1,
				'include_products' => 1,
			),
		) );
	}

	public function sanitize_settings( $input ) {
		$out = array();
		$out['sample_size']      = isset( $input['sample_size'] ) ? max( 1, min( 50, (int) $input['sample_size'] ) ) : 10;
		$out['include_home']     = ! empty( $input['include_home'] ) ? 1 : 0;
		$out['include_posts']    = ! empty( $input['include_posts'] ) ? 1 : 0;
		$out['include_pages']    = ! empty( $input['include_pages'] ) ? 1 : 0;
		$out['include_products'] = ! empty( $input['include_products'] ) ? 1 : 0;
		return $out;
	}

	public function enqueue_assets( $hook ) {
		if ( 'tools_page_schema-conflict-auditor' !== $hook ) {
			return;
		}
		wp_enqueue_style(
			'sca-admin',
			SCA_URL . 'assets/admin.css',
			array(),
			SCA_VERSION
		);
		wp_enqueue_script(
			'sca-admin',
			SCA_URL . 'assets/admin.js',
			array( 'jquery' ),
			SCA_VERSION,
			true
		);
		$license = new SCA_License();
		wp_localize_script( 'sca-admin', 'SCA', array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'sca_audit' ),
			'isPro'   => $license->is_pro() ? 1 : 0,
			'proUrl'  => 'https://kitmobley.com/plugins/' . SCA_SLUG . '/#pricing',
			'strings' => array(
				'scanning'      => __( 'Scanning…', 'schema-conflict-auditor' ),
				'no_conflicts'  => __( 'No conflicts detected.', 'schema-conflict-auditor' ),
				'error'         => __( 'Error', 'schema-conflict-auditor' ),
				'blocks'        => __( 'blocks', 'schema-conflict-auditor' ),
				'entities'      => __( 'entities', 'schema-conflict-auditor' ),
				'conflicts'     => __( 'conflicts', 'schema-conflict-auditor' ),
				'expand'        => __( 'Details', 'schema-conflict-auditor' ),
				'clean'         => __( 'Clean', 'schema-conflict-auditor' ),
				'merge'         => __( 'Merge into one @graph', 'schema-conflict-auditor' ),
				'merging'       => __( 'Merging…', 'schema-conflict-auditor' ),
				'merged'        => __( 'Merged JSON-LD', 'schema-conflict-auditor' ),
				'merge_pro'     => __( 'Auto-merger is a Pro feature. Activate a license or upgrade.', 'schema-conflict-auditor' ),
				'copy'          => __( 'Copy', 'schema-conflict-auditor' ),
				'copied'        => __( 'Copied!', 'schema-conflict-auditor' ),
				'download'      => __( 'Download .json', 'schema-conflict-auditor' ),
			),
		) );
	}

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'schema-conflict-auditor' ) );
		}

		$tab_slug = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'audit';
		if ( ! in_array( $tab_slug, array( 'audit', 'license', 'settings' ), true ) ) {
			$tab_slug = 'audit';
		}
		$license = new SCA_License();
		?>
		<div class="wrap sca-wrap">
			<h1><?php esc_html_e( 'Schema Conflict Auditor', 'schema-conflict-auditor' ); ?>
				<?php if ( $license->is_pro() ) : ?>
					<span class="sca-pro-badge">PRO · <?php echo esc_html( ucfirst( (string) $license->tier() ) ); ?></span>
				<?php endif; ?>
			</h1>

			<nav class="nav-tab-wrapper sca-tabs">
				<?php
				$this->tab_link( 'audit',    __( 'Audit',    'schema-conflict-auditor' ), $tab_slug );
				$this->tab_link( 'license',  __( 'License',  'schema-conflict-auditor' ), $tab_slug );
				$this->tab_link( 'settings', __( 'Settings', 'schema-conflict-auditor' ), $tab_slug );
				?>
			</nav>

			<div class="sca-tab-content">
				<?php
				if ( 'license' === $tab_slug ) {
					$this->render_license_tab( $license );
				} elseif ( 'settings' === $tab_slug ) {
					$this->render_settings_tab();
				} else {
					$this->render_audit_tab();
				}
				?>
			</div>
		</div>
		<?php
	}

	private function tab_link( $slug, $label, $current ) {
		$url = add_query_arg( array( 'page' => 'schema-conflict-auditor', 'tab' => $slug ), admin_url( 'tools.php' ) );
		$cls = 'nav-tab' . ( $slug === $current ? ' nav-tab-active' : '' );
		printf(
			'<a class="%s" href="%s">%s</a>',
			esc_attr( $cls ),
			esc_url( $url ),
			esc_html( $label )
		);
	}

	private function render_audit_tab() {
		$auditor = new SCA_Auditor();
		$urls    = $auditor->build_sample_urls();
		?>
		<p class="sca-lede"><?php esc_html_e( 'Scans your site for duplicate and conflicting JSON-LD schema. Diagnoses the mess without touching your existing SEO plugin.', 'schema-conflict-auditor' ); ?></p>

		<div class="sca-actions">
			<button type="button" id="sca-run-audit" class="button button-primary button-hero">
				<?php esc_html_e( 'Run Audit', 'schema-conflict-auditor' ); ?>
			</button>
			<span class="sca-scope"><?php
				/* translators: %d: URL count */
				printf( esc_html__( '%d URLs will be scanned based on your settings.', 'schema-conflict-auditor' ), count( $urls ) );
			?></span>
		</div>

		<div id="sca-report" class="sca-report" aria-live="polite"></div>
		<?php
	}

	private function render_settings_tab() {
		$s = wp_parse_args( get_option( 'sca_settings', array() ), array(
			'sample_size'      => 10,
			'include_home'     => 1,
			'include_posts'    => 1,
			'include_pages'    => 1,
			'include_products' => 1,
		) );
		?>
		<form method="post" action="options.php" class="sca-settings">
			<?php settings_fields( 'sca_settings_group' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="sca_sample_size"><?php esc_html_e( 'Sample size', 'schema-conflict-auditor' ); ?></label></th>
					<td>
						<input name="sca_settings[sample_size]" id="sca_sample_size" type="number" min="1" max="50" value="<?php echo esc_attr( $s['sample_size'] ); ?>" class="small-text" />
						<p class="description"><?php esc_html_e( 'Total URLs to scan per audit (home + sampled posts, pages, products).', 'schema-conflict-auditor' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Content types', 'schema-conflict-auditor' ); ?></th>
					<td>
						<label><input type="checkbox" name="sca_settings[include_home]" value="1" <?php checked( $s['include_home'] ); ?> /> <?php esc_html_e( 'Homepage', 'schema-conflict-auditor' ); ?></label><br />
						<label><input type="checkbox" name="sca_settings[include_posts]" value="1" <?php checked( $s['include_posts'] ); ?> /> <?php esc_html_e( 'Recent posts', 'schema-conflict-auditor' ); ?></label><br />
						<label><input type="checkbox" name="sca_settings[include_pages]" value="1" <?php checked( $s['include_pages'] ); ?> /> <?php esc_html_e( 'Recent pages', 'schema-conflict-auditor' ); ?></label><br />
						<label><input type="checkbox" name="sca_settings[include_products]" value="1" <?php checked( $s['include_products'] ); ?> /> <?php esc_html_e( 'WooCommerce products', 'schema-conflict-auditor' ); ?></label>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Save Settings', 'schema-conflict-auditor' ) ); ?>
		</form>
		<?php
	}

	private function render_license_tab( SCA_License $license ) {
		$state = $license->get_state();
		$is_pro = $license->is_pro();
		$expires_label = '';
		if ( ! empty( $state['expires_at'] ) ) {
			$ts = strtotime( $state['expires_at'] );
			if ( $ts ) {
				$expires_label = date_i18n( get_option( 'date_format' ), $ts );
			}
		}
		?>
		<?php if ( $is_pro ) : ?>
			<div class="sca-license-card sca-license-active">
				<div class="sca-license-head">
					<h2><?php esc_html_e( 'Pro is active', 'schema-conflict-auditor' ); ?></h2>
					<span class="sca-badge clean">✓ <?php echo esc_html( $license->status_label() ); ?></span>
				</div>
				<dl class="sca-license-meta">
					<dt><?php esc_html_e( 'License key', 'schema-conflict-auditor' ); ?></dt>
					<dd><code><?php echo esc_html( $state['key'] ); ?></code></dd>
					<dt><?php esc_html_e( 'Tier', 'schema-conflict-auditor' ); ?></dt>
					<dd><?php echo esc_html( ucfirst( (string) $state['tier'] ) ); ?></dd>
					<dt><?php esc_html_e( 'Sites used', 'schema-conflict-auditor' ); ?></dt>
					<dd><?php echo esc_html( count( (array) $state['activated_sites'] ) . ' / ' . (int) $state['max_sites'] ); ?></dd>
					<?php if ( $expires_label ) : ?>
						<dt><?php esc_html_e( 'Renews', 'schema-conflict-auditor' ); ?></dt>
						<dd><?php echo esc_html( $expires_label ); ?></dd>
					<?php endif; ?>
				</dl>
				<p>
					<button type="button" class="button button-secondary" id="sca-license-remove">
						<?php esc_html_e( 'Deactivate this site', 'schema-conflict-auditor' ); ?>
					</button>
				</p>
			</div>
		<?php else : ?>
			<div class="sca-license-card">
				<h2><?php esc_html_e( 'Activate Pro', 'schema-conflict-auditor' ); ?></h2>
				<p class="sca-lede"><?php esc_html_e( 'Paste your license key from your purchase email. Pro unlocks the one-click auto-merger, automatic plugin updates, and priority support.', 'schema-conflict-auditor' ); ?></p>
				<?php if ( ! empty( $state['message'] ) && 'inactive' !== $state['status'] ) : ?>
					<div class="notice notice-error inline"><p><?php echo esc_html( $state['message'] ); ?></p></div>
				<?php endif; ?>
				<form id="sca-license-form" onsubmit="return false;">
					<p>
						<label for="sca-license-key"><strong><?php esc_html_e( 'License key', 'schema-conflict-auditor' ); ?></strong></label><br />
						<input type="text" id="sca-license-key" name="license_key" class="regular-text" placeholder="SCA-XXXX-XXXX-XXXX-XXXX" autocomplete="off" />
					</p>
					<p>
						<button type="submit" class="button button-primary" id="sca-license-activate">
							<?php esc_html_e( 'Activate', 'schema-conflict-auditor' ); ?>
						</button>
						<a href="https://kitmobley.com/plugins/<?php echo esc_attr( SCA_SLUG ); ?>/#pricing" target="_blank" rel="noopener" class="button button-secondary">
							<?php esc_html_e( 'Get a license', 'schema-conflict-auditor' ); ?> &rarr;
						</a>
					</p>
				</form>
			</div>
		<?php endif; ?>
		<?php
	}

	// ── AJAX handlers ──────────────────────────────────────────────

	public function ajax_run_audit() {
		check_ajax_referer( 'sca_audit', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden', 'schema-conflict-auditor' ) ), 403 );
		}
		$auditor = new SCA_Auditor();
		wp_send_json_success( array( 'urls' => $auditor->build_sample_urls() ) );
	}

	public function ajax_audit_url() {
		check_ajax_referer( 'sca_audit', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden', 'schema-conflict-auditor' ) ), 403 );
		}
		$url = isset( $_POST['url'] ) ? esc_url_raw( wp_unslash( $_POST['url'] ) ) : '';
		if ( empty( $url ) ) {
			wp_send_json_error( array( 'message' => __( 'Missing url', 'schema-conflict-auditor' ) ), 400 );
		}
		$auditor = new SCA_Auditor();
		$report  = $auditor->audit_urls( array( $url ) );
		wp_send_json_success( array( 'row' => $report[0] ) );
	}

	/**
	 * PRO: fetch a URL, parse, produce merged @graph.
	 */
	public function ajax_merge_url() {
		check_ajax_referer( 'sca_audit', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden', 'schema-conflict-auditor' ) ), 403 );
		}
		$license = new SCA_License();
		if ( ! $license->is_pro() ) {
			wp_send_json_error( array( 'message' => __( 'Auto-merger requires a Pro license.', 'schema-conflict-auditor' ) ), 402 );
		}
		$url = isset( $_POST['url'] ) ? esc_url_raw( wp_unslash( $_POST['url'] ) ) : '';
		if ( empty( $url ) ) {
			wp_send_json_error( array( 'message' => __( 'Missing url', 'schema-conflict-auditor' ) ), 400 );
		}
		$fetcher = new SCA_Fetcher();
		$html    = $fetcher->fetch( $url );
		if ( is_wp_error( $html ) ) {
			wp_send_json_error( array( 'message' => $html->get_error_message() ), 400 );
		}
		$parser   = new SCA_Parser();
		$blocks   = $parser->extract_blocks( $html );
		$entities = $parser->flatten_entities( $blocks );

		$merger = new SCA_Merger( $parser );
		$result = $merger->merge( $entities, $url );
		$script = $merger->to_script_block( $result['merged'] );

		wp_send_json_success( array(
			'merged_json'    => wp_json_encode( $result['merged'], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ),
			'script_block'   => $script,
			'discarded_count'=> $result['discarded_count'],
			'notes'          => $result['notes'],
		) );
	}

	public function ajax_license_save() {
		check_ajax_referer( 'sca_audit', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden', 'schema-conflict-auditor' ) ), 403 );
		}
		$key = isset( $_POST['license_key'] ) ? sanitize_text_field( wp_unslash( $_POST['license_key'] ) ) : '';
		if ( empty( $key ) ) {
			wp_send_json_error( array( 'message' => __( 'License key required', 'schema-conflict-auditor' ) ), 400 );
		}
		$license = new SCA_License();
		$state   = $license->activate( $key );
		if ( 'active' === $state['status'] ) {
			// Bust update cache so Pro tier package appears immediately.
			( new SCA_Updater() )->bust_cache();
			wp_send_json_success( array( 'state' => $state, 'message' => __( 'License activated.', 'schema-conflict-auditor' ) ) );
		}
		wp_send_json_error( array(
			'state'   => $state,
			'message' => ! empty( $state['message'] ) ? $state['message'] : __( 'Activation failed.', 'schema-conflict-auditor' ),
		), 200 );
	}

	public function ajax_license_remove() {
		check_ajax_referer( 'sca_audit', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden', 'schema-conflict-auditor' ) ), 403 );
		}
		( new SCA_License() )->deactivate();
		( new SCA_Updater() )->bust_cache();
		wp_send_json_success( array( 'message' => __( 'Site deactivated.', 'schema-conflict-auditor' ) ) );
	}
}
