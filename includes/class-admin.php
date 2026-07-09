<?php
/**
 * Admin — WP admin surface: menu, settings, scan runner, report render.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class SCA_Admin {

	public function __construct() {
		add_action( 'admin_menu',                array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts',     array( $this, 'enqueue_assets' ) );
		add_action( 'wp_ajax_sca_run_audit',     array( $this, 'ajax_run_audit' ) );
		add_action( 'wp_ajax_sca_audit_url',     array( $this, 'ajax_audit_url' ) );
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
		wp_localize_script( 'sca-admin', 'SCA', array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'sca_audit' ),
			'strings' => array(
				'scanning'      => __( 'Scanning…', 'schema-conflict-auditor' ),
				'no_conflicts'  => __( 'No conflicts detected.', 'schema-conflict-auditor' ),
				'error'         => __( 'Error', 'schema-conflict-auditor' ),
				'blocks'        => __( 'blocks', 'schema-conflict-auditor' ),
				'entities'      => __( 'entities', 'schema-conflict-auditor' ),
				'conflicts'     => __( 'conflicts', 'schema-conflict-auditor' ),
				'expand'        => __( 'Details', 'schema-conflict-auditor' ),
				'clean'         => __( 'Clean', 'schema-conflict-auditor' ),
			),
		) );
	}

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'schema-conflict-auditor' ) );
		}

		$auditor = new SCA_Auditor();
		$urls    = $auditor->build_sample_urls();
		?>
		<div class="wrap sca-wrap">
			<h1><?php esc_html_e( 'Schema Conflict Auditor', 'schema-conflict-auditor' ); ?></h1>
			<p class="sca-lede"><?php esc_html_e( 'Scans your site for duplicate and conflicting JSON-LD schema. Diagnoses the mess without touching your existing SEO plugin.', 'schema-conflict-auditor' ); ?></p>

			<div class="sca-actions">
				<button type="button" id="sca-run-audit" class="button button-primary button-hero">
					<?php esc_html_e( 'Run Audit', 'schema-conflict-auditor' ); ?>
				</button>
				<span class="sca-scope"><?php
					/* translators: %d: URL count */
					printf( esc_html__( '%d URLs will be scanned based on your settings below.', 'schema-conflict-auditor' ), count( $urls ) );
				?></span>
			</div>

			<div id="sca-report" class="sca-report" aria-live="polite"></div>

			<hr />

			<h2><?php esc_html_e( 'Settings', 'schema-conflict-auditor' ); ?></h2>
			<form method="post" action="options.php" class="sca-settings">
				<?php settings_fields( 'sca_settings_group' ); ?>
				<?php $s = wp_parse_args( get_option( 'sca_settings', array() ), array(
					'sample_size'      => 10,
					'include_home'     => 1,
					'include_posts'    => 1,
					'include_pages'    => 1,
					'include_products' => 1,
				) ); ?>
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

			<hr />

			<div class="sca-upsell">
				<h3><?php esc_html_e( 'Coming in Pro', 'schema-conflict-auditor' ); ?></h3>
				<ul>
					<li><?php esc_html_e( 'Auto-merger that dedupes competing @graph blocks', 'schema-conflict-auditor' ); ?></li>
					<li><?php esc_html_e( 'Per-post schema overrides', 'schema-conflict-auditor' ); ?></li>
					<li><?php esc_html_e( 'Weekly cron audits with email alerts', 'schema-conflict-auditor' ); ?></li>
					<li><?php esc_html_e( 'Google Rich Results validation integration', 'schema-conflict-auditor' ); ?></li>
					<li><?php esc_html_e( 'Agency multi-site dashboard', 'schema-conflict-auditor' ); ?></li>
				</ul>
				<p><a href="https://kitmobley.com/plugins/schema-conflict-auditor/" target="_blank" rel="noopener" class="button button-secondary"><?php esc_html_e( 'Get notified when Pro ships', 'schema-conflict-auditor' ); ?> &rarr;</a></p>
			</div>
		</div>
		<?php
	}

	/**
	 * AJAX: return the URL list for the client to iterate.
	 */
	public function ajax_run_audit() {
		check_ajax_referer( 'sca_audit', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden', 'schema-conflict-auditor' ) ), 403 );
		}
		$auditor = new SCA_Auditor();
		wp_send_json_success( array( 'urls' => $auditor->build_sample_urls() ) );
	}

	/**
	 * AJAX: audit one URL, return its report row.
	 */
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
}
