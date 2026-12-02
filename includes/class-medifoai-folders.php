<?php
/**
 * Media folders: hierarchical taxonomy on attachments, list-view
 * sidebar UI, bulk assignment, and query filtering.
 *
 * @package MediaFoldersAIAltText
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Medifoai_Folders {

	const TAXONOMY = 'medifoai_folder';

	public function __construct() {
		add_action( 'init', array( __CLASS__, 'register_taxonomy' ) );
		add_filter( 'admin_body_class', array( $this, 'add_body_class' ) );
		add_action( 'pre_get_posts', array( $this, 'filter_media_query' ) );
		add_filter( 'ajax_query_attachments_args', array( $this, 'filter_ajax_attachments_args' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_notices', array( $this, 'render_sidebar_template' ), 999 );
		add_action( 'admin_notices', array( $this, 'admin_notices' ) );
		add_filter( 'bulk_actions-upload', array( $this, 'register_bulk_action' ) );
		add_filter( 'handle_bulk_actions-upload', array( $this, 'handle_bulk_action' ), 10, 3 );
		add_filter( 'attachment_fields_to_edit', array( $this, 'add_folder_field' ), 10, 2 );
		add_filter( 'attachment_fields_to_save', array( $this, 'save_folder_field' ), 10, 2 );
		add_action( 'admin_post_medifoai_create_folder', array( $this, 'handle_create_folder' ) );
		add_action( 'admin_post_medifoai_rename_folder', array( $this, 'handle_rename_folder' ) );
		add_action( 'admin_post_medifoai_delete_folder', array( $this, 'handle_delete_folder' ) );
	}

	/**
	 * Register the hierarchical folder taxonomy on attachments.
	 * Called on init and from the activation hook.
	 */
	public static function register_taxonomy() {
		if ( taxonomy_exists( self::TAXONOMY ) ) {
			return;
		}

		$labels = array(
			'name'              => __( 'Media Folders', 'media-folders-ai-alt-text' ),
			'singular_name'     => __( 'Media Folder', 'media-folders-ai-alt-text' ),
			'search_items'      => __( 'Search Folders', 'media-folders-ai-alt-text' ),
			'all_items'         => __( 'All Folders', 'media-folders-ai-alt-text' ),
			'parent_item'       => __( 'Parent Folder', 'media-folders-ai-alt-text' ),
			'parent_item_colon' => __( 'Parent Folder:', 'media-folders-ai-alt-text' ),
			'edit_item'         => __( 'Edit Folder', 'media-folders-ai-alt-text' ),
			'update_item'       => __( 'Update Folder', 'media-folders-ai-alt-text' ),
			'add_new_item'      => __( 'Add New Folder', 'media-folders-ai-alt-text' ),
			'new_item_name'     => __( 'New Folder Name', 'media-folders-ai-alt-text' ),
			'menu_name'         => __( 'Folders', 'media-folders-ai-alt-text' ),
		);

		register_taxonomy(
			self::TAXONOMY,
			array( 'attachment' ),
			array(
				'labels'            => $labels,
				'public'            => false,
				'show_ui'           => false,
				'show_admin_column' => false,
				'hierarchical'      => true,
				// No query var: the plugin reads its own "medifoai_folder"
				// filter parameter from the URL itself. A taxonomy
				// query var with the same name would make WP_Query
				// auto-add a clause matching the value against term
				// slugs, which breaks folder filtering in list view.
				'query_var'         => false,
				// Attachments use the "inherit" post status, which the
				// default term count callback (publish-only) never
				// counts; count all term relationships instead.
				'update_count_callback' => '_update_generic_term_count',
				'rewrite'           => false,
				'capabilities'      => array(
					'manage_terms' => 'upload_files',
					'edit_terms'   => 'upload_files',
					'delete_terms' => 'upload_files',
					'assign_terms' => 'upload_files',
				),
			)
		);
	}

	/**
	 * Read the requested folder filter from the URL.
	 *
	 * @return string|int|null 'all', 0 for Uncategorized, a term ID,
	 *                         or null when no filter was requested.
	 */
	private function get_requested_folder() {
		if ( ! isset( $_GET['medifoai_folder'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter value.
			return null;
		}
		$raw = sanitize_text_field( wp_unslash( $_GET['medifoai_folder'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter value.
		if ( 'all' === $raw || '' === $raw ) {
			return 'all';
		}
		return absint( $raw );
	}

	/**
	 * Whether the Media Library is currently in grid mode. Mirrors
	 * how upload.php itself decides: an explicit mode request wins,
	 * otherwise the stored user preference applies.
	 *
	 * @return bool
	 */
	private function is_grid_mode() {
		if ( isset( $_GET['mode'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view mode.
			return 'grid' === sanitize_text_field( wp_unslash( $_GET['mode'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view mode.
		}
		return 'grid' === (string) get_user_option( 'media_library_mode' );
	}

	/**
	 * Flag the Media Library list view with a body class so the
	 * stylesheet can float the folder sidebar beside the media
	 * list. Grid mode has no sidebar, so it gets no class and no
	 * layout change.
	 *
	 * @param string $classes Space-separated admin body classes.
	 * @return string Modified classes.
	 */
	public function add_body_class( $classes ) {
		$screen = get_current_screen();
		if ( $screen && 'upload' === $screen->id && ! $this->is_grid_mode() ) {
			$classes .= ' medifoai-has-folder-sidebar';
		}
		return $classes;
	}

	/**
	 * Build the tax_query clause for a folder selection.
	 *
	 * @param string|int $folder 'all', 0 (Uncategorized) or a term ID.
	 * @return array|null Tax query clause, or null for no filtering.
	 */
	private function build_tax_clause( $folder ) {
		if ( 'all' === $folder || null === $folder ) {
			return null;
		}
		if ( 0 === $folder ) {
			return array(
				'taxonomy' => self::TAXONOMY,
				'operator' => 'NOT EXISTS',
			);
		}
		return array(
			'taxonomy'         => self::TAXONOMY,
			'field'            => 'term_id',
			'terms'            => array( (int) $folder ),
			'include_children' => true,
		);
	}

	/**
	 * Filter the main Media Library list query by folder.
	 *
	 * @param WP_Query $query The query being built.
	 */
	public function filter_media_query( $query ) {
		if ( ! is_admin() || ! $query->is_main_query() ) {
			return;
		}
		if ( 'attachment' !== $query->get( 'post_type' ) ) {
			return;
		}
		$folder = $this->get_requested_folder();
		$clause = $this->build_tax_clause( $folder );
		if ( null === $clause ) {
			return;
		}
		$tax_query   = (array) $query->get( 'tax_query' );
		$tax_query[] = $clause;
		$query->set( 'tax_query', $tax_query );
	}

	/**
	 * Filter media modal (grid) attachment queries. The grid filter
	 * dropdown passes an "medifoai_folder" query prop, translated here.
	 *
	 * The Uncategorized selection is sent as the explicit string
	 * "uncategorized": the earlier "0" value is falsy and did not
	 * survive the Backbone props -> query-attachments pipeline as
	 * a usable argument (a numeric term ID does), so the NOT EXISTS
	 * clause was never added and the grid stayed unfiltered. The
	 * legacy "0"/"none" values are still mapped for safety, and if
	 * the prop was dropped from the filtered args entirely, the
	 * raw request value is used as a fallback.
	 *
	 * @param array $args WP_Query arguments for the AJAX attachment query.
	 * @return array Modified arguments.
	 */
	public function filter_ajax_attachments_args( $args ) {
		$raw = null;
		if ( isset( $args['medifoai_folder'] ) ) {
			$raw = $args['medifoai_folder'];
			unset( $args['medifoai_folder'] );
		} elseif ( isset( $_REQUEST['query'] ) && is_array( $_REQUEST['query'] ) && isset( $_REQUEST['query']['medifoai_folder'] ) && is_scalar( $_REQUEST['query']['medifoai_folder'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter value from the core media query request.
			$raw = sanitize_text_field( wp_unslash( $_REQUEST['query']['medifoai_folder'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter value from the core media query request.
		}
		if ( null === $raw ) {
			return $args;
		}
		if ( is_string( $raw ) ) {
			$raw = strtolower( trim( $raw ) );
		}
		if ( '' === $raw || 'all' === $raw ) {
			// "All Folders": no tax_query clause at all.
			return $args;
		}
		if ( 'uncategorized' === $raw || 'none' === $raw || '0' === $raw || 0 === $raw ) {
			$folder = 0;
		} elseif ( is_numeric( $raw ) ) {
			$folder = (int) $raw;
		} else {
			return $args;
		}
		$clause = $this->build_tax_clause( $folder );
		if ( null !== $clause ) {
			if ( ! isset( $args['tax_query'] ) || ! is_array( $args['tax_query'] ) ) {
				$args['tax_query'] = array();
			}
			$args['tax_query'][] = $clause;
		}
		return $args;
	}

	/**
	 * Enqueue sidebar/modal assets on the Media Library screen.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue_assets( $hook ) {
		if ( 'upload.php' !== $hook ) {
			return;
		}
		wp_enqueue_style(
			'medifoai-folders',
			MEDIFOAI_PLUGIN_URL . 'assets/css/admin.css',
			array(),
			MEDIFOAI_VERSION
		);
		wp_enqueue_script(
			'medifoai-folders',
			MEDIFOAI_PLUGIN_URL . 'assets/js/media-folders.js',
			array( 'jquery' ),
			MEDIFOAI_VERSION,
			true
		);
		wp_localize_script(
			'medifoai-folders',
			'MedifoaiFoldersData',
			array(
				'folders' => $this->get_flat_folder_list(),
				'strings' => array(
					'allFolders'    => __( 'All Folders', 'media-folders-ai-alt-text' ),
					'uncategorized' => __( 'Uncategorized', 'media-folders-ai-alt-text' ),
					'selectFolder'  => __( '— Select folder —', 'media-folders-ai-alt-text' ),
					'confirmDelete' => __( 'Delete this folder? Its media will move to Uncategorized; no files will be deleted.', 'media-folders-ai-alt-text' ),
				),
			)
		);
	}

	/**
	 * Flat list of folders with depth, for dropdowns and the grid filter.
	 *
	 * @param int $parent Parent term ID.
	 * @param int $depth  Current depth.
	 * @return array List of arrays with id, name, depth.
	 */
	private function get_flat_folder_list( $parent = 0, $depth = 0 ) {
		$list  = array();
		$terms = get_terms(
			array(
				'taxonomy'   => self::TAXONOMY,
				'hide_empty' => false,
				'parent'     => $parent,
				'orderby'    => 'name',
				'order'      => 'ASC',
			)
		);
		if ( is_wp_error( $terms ) ) {
			return $list;
		}
		foreach ( $terms as $term ) {
			$list[] = array(
				'id'    => (int) $term->term_id,
				'name'  => $term->name,
				'depth' => $depth,
			);
			$list   = array_merge( $list, $this->get_flat_folder_list( (int) $term->term_id, $depth + 1 ) );
		}
		return $list;
	}

	/**
	 * Count attachments that are in no folder.
	 *
	 * @return int
	 */
	private function count_uncategorized() {
		$query = new WP_Query(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => false,
				'tax_query'      => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
					array(
						'taxonomy' => self::TAXONOMY,
						'operator' => 'NOT EXISTS',
					),
				),
			)
		);
		return (int) $query->found_posts;
	}

	/**
	 * Count attachments assigned to one folder, including its child
	 * folders — the same set the folder filter shows. Counted live
	 * (like the All Media and Uncategorized counts) so the number is
	 * always correct, even for folders created before the taxonomy
	 * count callback was fixed.
	 *
	 * @param int $term_id Folder term ID.
	 * @return int
	 */
	private function count_folder_media( $term_id ) {
		$query = new WP_Query(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => false,
				'tax_query'      => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
					array(
						'taxonomy'         => self::TAXONOMY,
						'field'            => 'term_id',
						'terms'            => array( (int) $term_id ),
						'include_children' => true,
					),
				),
			)
		);
		return (int) $query->found_posts;
	}

	/**
	 * Count all attachments.
	 *
	 * @return int
	 */
	private function count_all_media() {
		$counts = wp_count_posts( 'attachment' );
		return isset( $counts->inherit ) ? (int) $counts->inherit : 0;
	}

	/**
	 * Render the folder tree items recursively.
	 *
	 * @param int        $parent Parent term ID.
	 * @param string|int $active Currently selected folder ('all', 0 or term ID).
	 * @return string HTML list items.
	 */
	private function render_tree_items( $parent, $active ) {
		$terms = get_terms(
			array(
				'taxonomy'   => self::TAXONOMY,
				'hide_empty' => false,
				'parent'     => $parent,
				'orderby'    => 'name',
				'order'      => 'ASC',
			)
		);
		if ( is_wp_error( $terms ) || empty( $terms ) ) {
			return '';
		}
		$html = '';
		foreach ( $terms as $term ) {
			$term_id  = (int) $term->term_id;
			$is_active = ( is_int( $active ) && $active === $term_id );
			$url       = add_query_arg( 'medifoai_folder', $term_id, admin_url( 'upload.php' ) );
			$html     .= '<li class="medifoai-folder-item">';
			$html     .= '<a class="medifoai-folder-link' . ( $is_active ? ' medifoai-active' : '' ) . '" href="' . esc_url( $url ) . '">';
			$html     .= '<span class="medifoai-folder-name">' . esc_html( $term->name ) . '</span>';
			$html     .= '<span class="medifoai-folder-count">' . esc_html( (string) $this->count_folder_media( $term_id ) ) . '</span>';
			$html     .= '</a>';
			$children  = $this->render_tree_items( $term_id, $active );
			if ( '' !== $children ) {
				$html .= '<ul class="medifoai-folder-children">' . $children . '</ul>';
			}
			$html .= '</li>';
		}
		return $html;
	}

	/**
	 * Print the sidebar markup into the Media Library list view.
	 * It is hooked to admin_notices at a late priority, which
	 * fires inside the content column (after any notices, before
	 * the page's .wrap), and the stylesheet floats it beside the
	 * media list in normal document flow — no fixed positioning
	 * and no JavaScript moves it — so it is fully visible and
	 * clickable whatever state the admin menu is in, on every
	 * list-view load, including when a folder filter is active.
	 * Grid mode has its own filter dropdown and gets no sidebar.
	 */
	public function render_sidebar_template() {
		$screen = get_current_screen();
		if ( ! $screen || 'upload' !== $screen->id ) {
			return;
		}
		if ( ! current_user_can( 'upload_files' ) ) {
			return;
		}
		if ( $this->is_grid_mode() ) {
			return;
		}
		$requested = $this->get_requested_folder();
		$active    = ( null === $requested ) ? 'all' : $requested;
		$base_url  = admin_url( 'upload.php' );

		$active_term = null;
		if ( is_int( $active ) && $active > 0 ) {
			$term = get_term( $active, self::TAXONOMY );
			if ( $term && ! is_wp_error( $term ) ) {
				$active_term = $term;
			}
		}
		?>
		<div id="medifoai-folder-sidebar">
				<h2 class="medifoai-sidebar-title"><?php echo esc_html__( 'Folders', 'media-folders-ai-alt-text' ); ?></h2>
				<ul class="medifoai-folder-tree">
					<li class="medifoai-folder-item">
						<a class="medifoai-folder-link<?php echo ( 'all' === $active ) ? ' medifoai-active' : ''; ?>" href="<?php echo esc_url( add_query_arg( 'medifoai_folder', 'all', $base_url ) ); ?>">
							<span class="medifoai-folder-name"><?php echo esc_html__( 'All Media', 'media-folders-ai-alt-text' ); ?></span>
							<span class="medifoai-folder-count"><?php echo esc_html( (string) $this->count_all_media() ); ?></span>
						</a>
					</li>
					<li class="medifoai-folder-item">
						<a class="medifoai-folder-link<?php echo ( 0 === $active ) ? ' medifoai-active' : ''; ?>" href="<?php echo esc_url( add_query_arg( 'medifoai_folder', '0', $base_url ) ); ?>">
							<span class="medifoai-folder-name"><?php echo esc_html__( 'Uncategorized', 'media-folders-ai-alt-text' ); ?></span>
							<span class="medifoai-folder-count"><?php echo esc_html( (string) $this->count_uncategorized() ); ?></span>
						</a>
					</li>
					<?php echo $this->render_tree_items( 0, $active ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with esc_html/esc_url above. ?>
				</ul>

				<?php if ( $active_term ) : ?>
					<div class="medifoai-folder-manage">
						<h3><?php echo esc_html__( 'Manage folder', 'media-folders-ai-alt-text' ); ?></h3>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="medifoai_rename_folder" />
							<input type="hidden" name="term_id" value="<?php echo esc_attr( (string) (int) $active_term->term_id ); ?>" />
							<?php wp_nonce_field( 'medifoai_rename_folder' ); ?>
							<label class="screen-reader-text" for="medifoai-rename-name"><?php echo esc_html__( 'Folder name', 'media-folders-ai-alt-text' ); ?></label>
							<input type="text" id="medifoai-rename-name" name="folder_name" value="<?php echo esc_attr( $active_term->name ); ?>" required />
							<button type="submit" class="button"><?php echo esc_html__( 'Rename', 'media-folders-ai-alt-text' ); ?></button>
						</form>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="medifoai-delete-folder-form">
							<input type="hidden" name="action" value="medifoai_delete_folder" />
							<input type="hidden" name="term_id" value="<?php echo esc_attr( (string) (int) $active_term->term_id ); ?>" />
							<?php wp_nonce_field( 'medifoai_delete_folder' ); ?>
							<button type="submit" class="button button-link-delete"><?php echo esc_html__( 'Delete folder', 'media-folders-ai-alt-text' ); ?></button>
						</form>
						<p class="description"><?php echo esc_html__( 'Deleting a folder never deletes media; its items move to Uncategorized.', 'media-folders-ai-alt-text' ); ?></p>
					</div>
				<?php endif; ?>

				<div class="medifoai-folder-create">
					<h3><?php echo esc_html__( 'New folder', 'media-folders-ai-alt-text' ); ?></h3>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="medifoai_create_folder" />
						<?php wp_nonce_field( 'medifoai_create_folder' ); ?>
						<label class="screen-reader-text" for="medifoai-new-folder-name"><?php echo esc_html__( 'Folder name', 'media-folders-ai-alt-text' ); ?></label>
						<input type="text" id="medifoai-new-folder-name" name="folder_name" placeholder="<?php echo esc_attr__( 'Folder name', 'media-folders-ai-alt-text' ); ?>" required />
						<label class="screen-reader-text" for="medifoai-new-folder-parent"><?php echo esc_html__( 'Parent folder', 'media-folders-ai-alt-text' ); ?></label>
						<select id="medifoai-new-folder-parent" name="folder_parent">
							<option value="0"><?php echo esc_html__( 'No parent', 'media-folders-ai-alt-text' ); ?></option>
							<?php foreach ( $this->get_flat_folder_list() as $folder ) : ?>
								<option value="<?php echo esc_attr( (string) $folder['id'] ); ?>"><?php echo esc_html( str_repeat( '— ', (int) $folder['depth'] ) . $folder['name'] ); ?></option>
							<?php endforeach; ?>
						</select>
						<button type="submit" class="button button-primary"><?php echo esc_html__( 'Create folder', 'media-folders-ai-alt-text' ); ?></button>
					</form>
				</div>
		</div>
		<?php
	}

	/**
	 * Redirect helper for folder form handlers.
	 *
	 * @param string $notice Notice key.
	 * @param mixed  $folder Folder to select after redirect.
	 */
	private function redirect_with_notice( $notice, $folder = 'all' ) {
		$url = add_query_arg(
			array(
				'medifoai_folder'   => $folder,
				'medifoai_notice' => $notice,
			),
			admin_url( 'upload.php' )
		);
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Handle the create-folder form.
	 */
	public function handle_create_folder() {
		if ( ! current_user_can( 'upload_files' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage folders.', 'media-folders-ai-alt-text' ) );
		}
		check_admin_referer( 'medifoai_create_folder' );
		$name   = isset( $_POST['folder_name'] ) ? sanitize_text_field( wp_unslash( $_POST['folder_name'] ) ) : '';
		$parent = isset( $_POST['folder_parent'] ) ? absint( $_POST['folder_parent'] ) : 0;
		if ( '' === $name ) {
			$this->redirect_with_notice( 'error' );
		}
		$result = wp_insert_term(
			$name,
			self::TAXONOMY,
			array( 'parent' => $parent )
		);
		if ( is_wp_error( $result ) ) {
			$this->redirect_with_notice( 'error' );
		}
		$this->redirect_with_notice( 'created', (int) $result['term_id'] );
	}

	/**
	 * Handle the rename-folder form.
	 */
	public function handle_rename_folder() {
		if ( ! current_user_can( 'upload_files' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage folders.', 'media-folders-ai-alt-text' ) );
		}
		check_admin_referer( 'medifoai_rename_folder' );
		$term_id = isset( $_POST['term_id'] ) ? absint( $_POST['term_id'] ) : 0;
		$name    = isset( $_POST['folder_name'] ) ? sanitize_text_field( wp_unslash( $_POST['folder_name'] ) ) : '';
		if ( $term_id <= 0 || '' === $name ) {
			$this->redirect_with_notice( 'error' );
		}
		$result = wp_update_term( $term_id, self::TAXONOMY, array( 'name' => $name ) );
		if ( is_wp_error( $result ) ) {
			$this->redirect_with_notice( 'error', $term_id );
		}
		$this->redirect_with_notice( 'renamed', $term_id );
	}

	/**
	 * Handle the delete-folder form. Deleting the term only removes
	 * the folder assignment; attachments themselves are untouched
	 * and simply become Uncategorized.
	 */
	public function handle_delete_folder() {
		if ( ! current_user_can( 'upload_files' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage folders.', 'media-folders-ai-alt-text' ) );
		}
		check_admin_referer( 'medifoai_delete_folder' );
		$term_id = isset( $_POST['term_id'] ) ? absint( $_POST['term_id'] ) : 0;
		if ( $term_id <= 0 ) {
			$this->redirect_with_notice( 'error' );
		}
		$result = wp_delete_term( $term_id, self::TAXONOMY );
		if ( is_wp_error( $result ) || false === $result ) {
			$this->redirect_with_notice( 'error' );
		}
		$this->redirect_with_notice( 'deleted', 'all' );
	}

	/**
	 * Show one-time admin notices after folder actions.
	 */
	public function admin_notices() {
		$screen = get_current_screen();
		if ( ! $screen || 'upload' !== $screen->id ) {
			return;
		}
		if ( ! isset( $_GET['medifoai_notice'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only notice key.
			return;
		}
		$notice   = sanitize_text_field( wp_unslash( $_GET['medifoai_notice'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only notice key.
		$messages = array(
			'created' => __( 'Folder created.', 'media-folders-ai-alt-text' ),
			'renamed' => __( 'Folder renamed.', 'media-folders-ai-alt-text' ),
			'deleted' => __( 'Folder deleted. Its media is now in Uncategorized.', 'media-folders-ai-alt-text' ),
			'error'   => __( 'Something went wrong with that folder action. Please try again.', 'media-folders-ai-alt-text' ),
		);
		if ( 'moved' === $notice ) {
			$count = isset( $_GET['medifoai_moved'] ) ? absint( $_GET['medifoai_moved'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only count.
			/* translators: %d: number of media items moved. */
			$message = sprintf( __( 'Moved %d media item(s) to the selected folder.', 'media-folders-ai-alt-text' ), $count );
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $message ) . '</p></div>';
			return;
		}
		if ( 'nofolder' === $notice ) {
			echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__( 'Please choose a target folder next to the bulk actions before using “Assign to Folder”.', 'media-folders-ai-alt-text' ) . '</p></div>';
			return;
		}
		if ( isset( $messages[ $notice ] ) ) {
			$class = ( 'error' === $notice ) ? 'notice-error' : 'notice-success';
			echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p>' . esc_html( $messages[ $notice ] ) . '</p></div>';
		}
	}

	/**
	 * Register the "Assign to Folder" bulk action.
	 *
	 * @param array $actions Existing bulk actions.
	 * @return array Modified bulk actions.
	 */
	public function register_bulk_action( $actions ) {
		$actions['medifoai_assign_folder'] = __( 'Assign to Folder', 'media-folders-ai-alt-text' );
		return $actions;
	}

	/**
	 * Handle the "Assign to Folder" bulk action. The target folder is
	 * read from the medifoai_target_folder select that the plugin JS adds
	 * next to the bulk action controls.
	 *
	 * @param string $redirect_url URL to redirect to after handling.
	 * @param string $action       The bulk action being run.
	 * @param array  $post_ids     Selected attachment IDs.
	 * @return string Redirect URL.
	 */
	public function handle_bulk_action( $redirect_url, $action, $post_ids ) {
		if ( 'medifoai_assign_folder' !== $action ) {
			return $redirect_url;
		}
		if ( ! current_user_can( 'upload_files' ) ) {
			return $redirect_url;
		}
		if ( ! isset( $_REQUEST['medifoai_target_folder'] ) || '' === $_REQUEST['medifoai_target_folder'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- bulk actions are nonce-verified by core.
			return add_query_arg( 'medifoai_notice', 'nofolder', $redirect_url );
		}
		$folder = absint( $_REQUEST['medifoai_target_folder'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- bulk actions are nonce-verified by core.
		$moved  = 0;
		foreach ( (array) $post_ids as $post_id ) {
			$post_id = (int) $post_id;
			if ( ! current_user_can( 'edit_post', $post_id ) ) {
				continue;
			}
			if ( $folder > 0 ) {
				$result = wp_set_object_terms( $post_id, array( $folder ), self::TAXONOMY, false );
			} else {
				$result = wp_set_object_terms( $post_id, array(), self::TAXONOMY, false );
			}
			if ( ! is_wp_error( $result ) ) {
				$moved++;
			}
		}
		$redirect_url = add_query_arg(
			array(
				'medifoai_notice' => 'moved',
				'medifoai_moved'  => $moved,
			),
			$redirect_url
		);
		if ( $folder > 0 ) {
			$redirect_url = add_query_arg( 'medifoai_folder', $folder, $redirect_url );
		}
		return $redirect_url;
	}

	/**
	 * Add a folder dropdown to the attachment edit screen (and the
	 * media modal details panel, which uses the same fields).
	 *
	 * @param array   $form_fields Existing form fields.
	 * @param WP_Post $post        The attachment post.
	 * @return array Modified form fields.
	 */
	public function add_folder_field( $form_fields, $post ) {
		$assigned = wp_get_object_terms( $post->ID, self::TAXONOMY, array( 'fields' => 'ids' ) );
		$current  = ( is_array( $assigned ) && ! empty( $assigned ) ) ? (int) $assigned[0] : 0;

		$options  = '<option value="0"' . selected( $current, 0, false ) . '>' . esc_html__( 'Uncategorized', 'media-folders-ai-alt-text' ) . '</option>';
		foreach ( $this->get_flat_folder_list() as $folder ) {
			$options .= '<option value="' . esc_attr( (string) $folder['id'] ) . '"' . selected( $current, (int) $folder['id'], false ) . '>'
				. esc_html( str_repeat( '— ', (int) $folder['depth'] ) . $folder['name'] ) . '</option>';
		}

		$form_fields['medifoai_folder'] = array(
			'label' => __( 'Folder', 'media-folders-ai-alt-text' ),
			'input' => 'html',
			'html'  => '<select name="attachments[' . (int) $post->ID . '][medifoai_folder]" id="attachments-' . (int) $post->ID . '-medifoai_folder">'
				. $options . '</select>',
		);
		return $form_fields;
	}

	/**
	 * Save the folder chosen in the attachment edit screen.
	 *
	 * @param array $post       Attachment post data.
	 * @param array $attachment Submitted attachment fields.
	 * @return array Unmodified post data.
	 */
	public function save_folder_field( $post, $attachment ) {
		if ( ! isset( $attachment['medifoai_folder'] ) ) {
			return $post;
		}
		if ( ! current_user_can( 'edit_post', (int) $post['ID'] ) ) {
			return $post;
		}
		$folder = absint( $attachment['medifoai_folder'] );
		if ( $folder > 0 ) {
			wp_set_object_terms( (int) $post['ID'], array( $folder ), self::TAXONOMY, false );
		} else {
			wp_set_object_terms( (int) $post['ID'], array(), self::TAXONOMY, false );
		}
		return $post;
	}
}
