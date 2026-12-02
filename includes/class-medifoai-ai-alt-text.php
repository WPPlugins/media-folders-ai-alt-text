<?php
/**
 * AI alt text: settings page, per-image generation, bulk generation
 * tool, and optional auto-generation on upload. Uses the site's own
 * OpenAI API key (bring your own key); images are sent to the OpenAI
 * API only on explicit user action, as disclosed in the readme.
 *
 * @package MediaFoldersAIAltText
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Medifoai_AI_Alt_Text {

	const OPTION_API_KEY = 'medifoai_openai_api_key';
	const OPTION_AUTO    = 'medifoai_auto_generate_on_upload';
	const OPTION_LANG    = 'medifoai_alt_text_language';
	const MODEL          = 'gpt-4o-mini';
	const API_URL        = 'https://api.openai.com/v1/chat/completions';

	/**
	 * Error codes after which a bulk run should stop, because every
	 * subsequent image would fail the same way.
	 *
	 * @var string[]
	 */
	private $fatal_error_codes = array( 'medifoai_no_key', 'medifoai_invalid_key', 'medifoai_rate_limit' );

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'add_admin_pages' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_filter( 'attachment_fields_to_edit', array( $this, 'add_generate_button_field' ), 20, 2 );
		add_action( 'wp_ajax_medifoai_generate_alt', array( $this, 'ajax_generate_single' ) );
		add_action( 'wp_ajax_medifoai_get_missing_ids', array( $this, 'ajax_get_missing_ids' ) );
		add_action( 'wp_ajax_medifoai_bulk_batch', array( $this, 'ajax_bulk_batch' ) );
		add_action( 'add_attachment', array( $this, 'maybe_auto_generate' ) );
	}

	/**
	 * Supported alt text languages (code => English name used in the
	 * API prompt).
	 *
	 * @return array
	 */
	public static function get_languages() {
		return array(
			'en' => 'English',
			'es' => 'Spanish',
			'fr' => 'French',
			'de' => 'German',
			'pt' => 'Portuguese',
			'it' => 'Italian',
			'nl' => 'Dutch',
			'ar' => 'Arabic',
			'ur' => 'Urdu',
			'hi' => 'Hindi',
			'ja' => 'Japanese',
			'zh' => 'Chinese (Simplified)',
		);
	}

	/**
	 * Add the bulk tool page and the settings page under Media.
	 */
	public function add_admin_pages() {
		add_submenu_page(
			'upload.php',
			__( 'AI Alt Text', 'media-folders-ai-alt-text' ),
			__( 'AI Alt Text', 'media-folders-ai-alt-text' ),
			'upload_files',
			'medifoai-ai-alt-text',
			array( $this, 'render_bulk_page' )
		);
		add_submenu_page(
			'upload.php',
			__( 'AI Alt Text Settings', 'media-folders-ai-alt-text' ),
			__( 'AI Alt Text Settings', 'media-folders-ai-alt-text' ),
			'manage_options',
			'medifoai-ai-settings',
			array( $this, 'render_settings_page' )
		);
	}

	/**
	 * Register plugin settings.
	 */
	public function register_settings() {
		register_setting(
			'medifoai_settings',
			self::OPTION_API_KEY,
			array(
				'type'              => 'string',
				'sanitize_callback' => array( $this, 'sanitize_api_key' ),
				'default'           => '',
			)
		);
		register_setting(
			'medifoai_settings',
			self::OPTION_AUTO,
			array(
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => false,
			)
		);
		register_setting(
			'medifoai_settings',
			self::OPTION_LANG,
			array(
				'type'              => 'string',
				'sanitize_callback' => array( $this, 'sanitize_language' ),
				'default'           => 'en',
			)
		);
	}

	/**
	 * Sanitize the API key. Leaving the field blank keeps the saved
	 * key (so the key is never echoed back into the page in full);
	 * the explicit "remove key" checkbox clears it.
	 *
	 * @param mixed $value Submitted value.
	 * @return string Sanitized key.
	 */
	public function sanitize_api_key( $value ) {
		// The Settings API has already verified the options nonce.
		if ( isset( $_POST['medifoai_remove_api_key'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by Settings API.
			return '';
		}
		$value = sanitize_text_field( (string) $value );
		if ( '' === $value ) {
			$existing = (string) get_option( self::OPTION_API_KEY, '' );
			if ( '' !== $existing ) {
				return $existing;
			}
		}
		return $value;
	}

	/**
	 * Sanitize the language option against the supported list.
	 *
	 * @param mixed $value Submitted value.
	 * @return string Language code.
	 */
	public function sanitize_language( $value ) {
		$value     = sanitize_text_field( (string) $value );
		$languages = self::get_languages();
		return isset( $languages[ $value ] ) ? $value : 'en';
	}

	/**
	 * Get the configured language's English name for the API prompt.
	 *
	 * @return string
	 */
	private function get_language_name() {
		$code      = (string) get_option( self::OPTION_LANG, 'en' );
		$languages = self::get_languages();
		return isset( $languages[ $code ] ) ? $languages[ $code ] : 'English';
	}

	/**
	 * A masked preview of the saved API key, for display only.
	 *
	 * @return string
	 */
	private function get_masked_key() {
		$key = (string) get_option( self::OPTION_API_KEY, '' );
		if ( '' === $key ) {
			return '';
		}
		if ( strlen( $key ) <= 8 ) {
			return '••••••••';
		}
		return substr( $key, 0, 3 ) . '••••••••' . substr( $key, -4 );
	}

	/**
	 * Whether an API key has been saved.
	 *
	 * @return bool
	 */
	private function has_api_key() {
		return '' !== (string) get_option( self::OPTION_API_KEY, '' );
	}

	/**
	 * Whether any AI generation route is available: the WordPress
	 * AI Client (WordPress 7.0+) or a saved OpenAI API key.
	 *
	 * @return bool
	 */
	private function has_ai_provider() {
		return $this->has_api_key() || function_exists( 'wp_ai_client_prompt' );
	}

	/**
	 * Enqueue the AI JavaScript on screens that need it.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue_assets( $hook ) {
		$allowed = array( 'upload.php', 'media.php', 'post.php', 'post-new.php' );
		if ( ! in_array( $hook, $allowed, true ) && false === strpos( $hook, 'medifoai-ai-alt-text' ) ) {
			return;
		}
		wp_enqueue_script(
			'medifoai-ai-alt-text',
			MEDIFOAI_PLUGIN_URL . 'assets/js/ai-alt-text.js',
			array( 'jquery' ),
			MEDIFOAI_VERSION,
			true
		);
		wp_localize_script(
			'medifoai-ai-alt-text',
			'MedifoaiAiData',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'medifoai_ai_nonce' ),
				'strings' => array(
					'generating'   => __( 'Generating…', 'media-folders-ai-alt-text' ),
					'generated'    => __( 'Alt text generated and saved.', 'media-folders-ai-alt-text' ),
					'failed'       => __( 'Generation failed:', 'media-folders-ai-alt-text' ),
					'working'      => __( 'Working…', 'media-folders-ai-alt-text' ),
					'done'         => __( 'Done.', 'media-folders-ai-alt-text' ),
					'stopped'      => __( 'Stopped because of an error:', 'media-folders-ai-alt-text' ),
					'requestError' => __( 'The request failed. Please try again.', 'media-folders-ai-alt-text' ),
					'ofTotal'      => __( 'of', 'media-folders-ai-alt-text' ),
				),
			)
		);
	}

	/**
	 * Add a "Generate alt text" button to the attachment edit screen
	 * and media modal details panel.
	 *
	 * @param array   $form_fields Existing form fields.
	 * @param WP_Post $post        The attachment post.
	 * @return array Modified form fields.
	 */
	public function add_generate_button_field( $form_fields, $post ) {
		if ( ! wp_attachment_is_image( $post ) ) {
			return $form_fields;
		}
		if ( ! current_user_can( 'upload_files' ) ) {
			return $form_fields;
		}
		$html = '<button type="button" class="button medifoai-generate-alt" data-attachment-id="' . esc_attr( (string) (int) $post->ID ) . '">'
			. esc_html__( 'Generate alt text', 'media-folders-ai-alt-text' )
			. '</button> <span class="medifoai-generate-status" aria-live="polite"></span>';
		if ( ! $this->has_ai_provider() ) {
			$html .= '<p class="description">'
				. esc_html__( 'To enable generation, add an OpenAI API key under Media → AI Alt Text Settings — or, on WordPress 7.0+, configure an AI provider for the WordPress AI Client.', 'media-folders-ai-alt-text' )
				. '</p>';
		}
		$form_fields['medifoai_generate_alt'] = array(
			'label' => __( 'AI Alt Text', 'media-folders-ai-alt-text' ),
			'input' => 'html',
			'html'  => $html,
		);
		return $form_fields;
	}

	/**
	 * Query IDs of image attachments that have no alt text.
	 *
	 * @param int $limit Maximum IDs to return.
	 * @return int[] Attachment IDs.
	 */
	private function get_missing_alt_ids( $limit = 2000 ) {
		$query = new WP_Query(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => 'image',
				'posts_per_page' => $limit,
				'fields'         => 'ids',
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					'relation' => 'OR',
					array(
						'key'     => '_wp_attachment_image_alt',
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'     => '_wp_attachment_image_alt',
						'value'   => '',
						'compare' => '=',
					),
				),
			)
		);
		return array_map( 'intval', (array) $query->posts );
	}

	/**
	 * Generate alt text for one attachment and save it to the
	 * attachment. The WordPress AI Client is used when available
	 * (WordPress 7.0+ with a configured provider); otherwise the
	 * plugin falls back to the OpenAI API with the saved API key.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string|WP_Error The generated alt text, or an error.
	 */
	public function generate_alt_text( $attachment_id ) {
		if ( ! wp_attachment_is_image( $attachment_id ) ) {
			return new WP_Error(
				'medifoai_not_image',
				__( 'This attachment is not an image.', 'media-folders-ai-alt-text' )
			);
		}
		$image_url = wp_get_attachment_url( $attachment_id );
		if ( ! $image_url ) {
			return new WP_Error(
				'medifoai_no_url',
				__( 'Could not find the image file URL.', 'media-folders-ai-alt-text' )
			);
		}

		/* translators: %s: language name, e.g. English. */
		$prompt = sprintf(
			'Write concise alt text for this image for accessibility and SEO, in %s. Maximum 125 characters. No quotes. Describe only what is visible.',
			$this->get_language_name()
		);

		$alt = $this->generate_via_ai_client( $attachment_id, $prompt );

		$client_error = null;
		if ( is_wp_error( $alt ) ) {
			$client_error = $alt;
			$alt          = null;
		}

		if ( null === $alt ) {
			$api_key = (string) get_option( self::OPTION_API_KEY, '' );
			if ( '' === $api_key ) {
				if ( null !== $client_error ) {
					return $client_error;
				}
				return new WP_Error(
					'medifoai_no_key',
					__( 'No AI provider is available. On WordPress 7.0+, configure an AI provider for the WordPress AI Client, or add an OpenAI API key under Media → AI Alt Text Settings.', 'media-folders-ai-alt-text' )
				);
			}
			$alt = $this->generate_via_openai( $api_key, $image_url, $prompt );
			if ( is_wp_error( $alt ) ) {
				return $alt;
			}
		}

		$alt = sanitize_text_field( trim( $alt, " \t\n\r\0\x0B\"'" ) );
		if ( '' === $alt ) {
			return new WP_Error(
				'medifoai_empty_result',
				__( 'The AI service returned an empty result for this image.', 'media-folders-ai-alt-text' )
			);
		}
		if ( function_exists( 'mb_strlen' ) && mb_strlen( $alt ) > 125 ) {
			$alt = rtrim( mb_substr( $alt, 0, 125 ) );
			$last_space = strrpos( $alt, ' ' );
			if ( false !== $last_space && $last_space > 60 ) {
				$alt = rtrim( substr( $alt, 0, $last_space ) );
			}
		}

		update_post_meta( $attachment_id, '_wp_attachment_image_alt', $alt );
		return $alt;
	}

	/**
	 * Generate alt text through the WordPress AI Client.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $prompt        The alt text prompt.
	 * @return string|WP_Error|null Generated text, an error, or null when
	 *                              the AI Client is not available at all
	 *                              (WordPress below 7.0).
	 */
	private function generate_via_ai_client( $attachment_id, $prompt ) {
		if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
			return null;
		}
		$data_uri = $this->image_data_uri( $attachment_id );
		if ( is_wp_error( $data_uri ) ) {
			return $data_uri;
		}
		try {
			$result = wp_ai_client_prompt()
				->with_text( $prompt )
				->with_file( $data_uri )
				->generate_text();
		} catch ( \Throwable $e ) {
			return new WP_Error( 'medifoai_ai_client_failed', $e->getMessage() );
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return (string) $result;
	}

	/**
	 * Build a base64 data URI for an attachment's image, reading the
	 * local file when possible and falling back to an HTTP fetch.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string|WP_Error The data URI, or an error.
	 */
	private function image_data_uri( $attachment_id ) {
		$path = get_attached_file( $attachment_id );
		if ( $path && file_exists( $path ) ) {
			$contents = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading the site's own local attachment file to send to the AI service.
			if ( false !== $contents && '' !== $contents ) {
				$filetype = wp_check_filetype( $path );
				$mime     = ! empty( $filetype['type'] ) ? $filetype['type'] : 'image/jpeg';
				return 'data:' . $mime . ';base64,' . base64_encode( $contents ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Required to build the data URI the AI Client expects.
			}
		}
		$image_url = wp_get_attachment_url( $attachment_id );
		$response  = wp_remote_get( (string) $image_url, array( 'timeout' => 30 ) );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return new WP_Error(
				'medifoai_image_fetch_failed',
				/* translators: %d: HTTP status code. */
				sprintf( __( 'Could not fetch the image (HTTP %d).', 'media-folders-ai-alt-text' ), $code )
			);
		}
		$body = wp_remote_retrieve_body( $response );
		if ( '' === $body ) {
			return new WP_Error(
				'medifoai_image_fetch_empty',
				__( 'The fetched image was empty.', 'media-folders-ai-alt-text' )
			);
		}
		$mime = wp_remote_retrieve_header( $response, 'content-type' );
		if ( ! is_string( $mime ) || 0 !== strpos( $mime, 'image/' ) ) {
			$filetype = wp_check_filetype( (string) $image_url );
			$mime     = ! empty( $filetype['type'] ) ? $filetype['type'] : 'image/jpeg';
		}
		return 'data:' . $mime . ';base64,' . base64_encode( $body ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Required to build the data URI the AI Client expects.
	}

	/**
	 * Generate alt text by calling the OpenAI API directly with the
	 * site's own API key (fallback for sites without the WordPress
	 * AI Client).
	 *
	 * @param string $api_key   The saved OpenAI API key.
	 * @param string $image_url Public URL of the image.
	 * @param string $prompt    The alt text prompt.
	 * @return string|WP_Error The raw generated text, or an error.
	 */
	private function generate_via_openai( $api_key, $image_url, $prompt ) {
		$body = array(
			'model'      => self::MODEL,
			'max_tokens' => 100,
			'messages'   => array(
				array(
					'role'    => 'user',
					'content' => array(
						array(
							'type' => 'text',
							'text' => $prompt,
						),
						array(
							'type'      => 'image_url',
							'image_url' => array( 'url' => $image_url ),
						),
					),
				),
			),
		);

		$response = wp_remote_post(
			self::API_URL,
			array(
				'timeout' => 60,
				'headers' => array(
					'Authorization' => 'Bearer ' . $api_key,
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode( $body ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'medifoai_request_failed',
				/* translators: %s: underlying error message. */
				sprintf( __( 'The request to OpenAI failed: %s', 'media-folders-ai-alt-text' ), $response->get_error_message() )
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 401 === $status ) {
			return new WP_Error(
				'medifoai_invalid_key',
				__( 'OpenAI rejected the API key (401). Check the key under Media → AI Alt Text Settings.', 'media-folders-ai-alt-text' )
			);
		}
		if ( 429 === $status ) {
			return new WP_Error(
				'medifoai_rate_limit',
				__( 'OpenAI rate limit reached (429). Please wait a moment and try again.', 'media-folders-ai-alt-text' )
			);
		}
		if ( 200 !== $status ) {
			return new WP_Error(
				'medifoai_api_error',
				/* translators: %d: HTTP status code returned by the API. */
				sprintf( __( 'OpenAI returned an unexpected response (HTTP %d). Please try again.', 'media-folders-ai-alt-text' ), $status )
			);
		}

		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$text = '';
		if ( isset( $data['choices'][0]['message']['content'] ) && is_string( $data['choices'][0]['message']['content'] ) ) {
			$text = $data['choices'][0]['message']['content'];
		}
		return $text;
	}

	/**
	 * AJAX: generate alt text for a single attachment.
	 */
	public function ajax_generate_single() {
		check_ajax_referer( 'medifoai_ai_nonce', 'nonce' );
		if ( ! current_user_can( 'upload_files' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'media-folders-ai-alt-text' ) ), 403 );
		}
		$attachment_id = isset( $_POST['attachment_id'] ) ? absint( $_POST['attachment_id'] ) : 0;
		if ( $attachment_id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Invalid attachment.', 'media-folders-ai-alt-text' ) ), 400 );
		}
		$result = $this->generate_alt_text( $attachment_id );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		wp_send_json_success(
			array(
				'alt'           => $result,
				'attachment_id' => $attachment_id,
			)
		);
	}

	/**
	 * AJAX: return the IDs of images missing alt text.
	 */
	public function ajax_get_missing_ids() {
		check_ajax_referer( 'medifoai_ai_nonce', 'nonce' );
		if ( ! current_user_can( 'upload_files' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'media-folders-ai-alt-text' ) ), 403 );
		}
		$ids = $this->get_missing_alt_ids();
		wp_send_json_success(
			array(
				'ids'   => $ids,
				'count' => count( $ids ),
			)
		);
	}

	/**
	 * AJAX: generate alt text for a batch of up to 5 attachments.
	 */
	public function ajax_bulk_batch() {
		check_ajax_referer( 'medifoai_ai_nonce', 'nonce' );
		if ( ! current_user_can( 'upload_files' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'media-folders-ai-alt-text' ) ), 403 );
		}
		$raw_ids = array();
		if ( isset( $_POST['ids'] ) && is_array( $_POST['ids'] ) ) {
			$raw_ids = array_map( 'absint', wp_unslash( $_POST['ids'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- values are absint-cast.
		}
		$ids = array_slice( array_filter( $raw_ids ), 0, 5 );
		if ( empty( $ids ) ) {
			wp_send_json_error( array( 'message' => __( 'No attachments in this batch.', 'media-folders-ai-alt-text' ) ), 400 );
		}
		$results = array();
		foreach ( $ids as $attachment_id ) {
			$result = $this->generate_alt_text( (int) $attachment_id );
			if ( is_wp_error( $result ) ) {
				$results[] = array(
					'id'      => (int) $attachment_id,
					'success' => false,
					'message' => $result->get_error_message(),
					'fatal'   => in_array( $result->get_error_code(), $this->fatal_error_codes, true ),
				);
			} else {
				$results[] = array(
					'id'      => (int) $attachment_id,
					'success' => true,
					'alt'     => $result,
					'fatal'   => false,
				);
			}
		}
		wp_send_json_success( array( 'results' => $results ) );
	}

	/**
	 * Auto-generate alt text on upload when the setting is enabled.
	 * Runs only when an AI route is available (the WordPress AI
	 * Client, or a saved API key); errors are ignored silently
	 * because there is no UI to report them to during upload.
	 *
	 * @param int $attachment_id The new attachment ID.
	 */
	public function maybe_auto_generate( $attachment_id ) {
		if ( ! get_option( self::OPTION_AUTO, false ) ) {
			return;
		}
		if ( ! $this->has_ai_provider() ) {
			return;
		}
		if ( ! wp_attachment_is_image( $attachment_id ) ) {
			return;
		}
		$existing = get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );
		if ( is_string( $existing ) && '' !== $existing ) {
			return;
		}
		$this->generate_alt_text( (int) $attachment_id );
	}

	/**
	 * Render the settings page (Media → AI Alt Text Settings).
	 */
	public function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'media-folders-ai-alt-text' ) );
		}
		$masked = $this->get_masked_key();
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'AI Alt Text Settings', 'media-folders-ai-alt-text' ); ?></h1>
			<?php settings_errors(); ?>
			<form method="post" action="options.php">
				<?php settings_fields( 'medifoai_settings' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">
							<label for="medifoai_openai_api_key"><?php echo esc_html__( 'OpenAI API key', 'media-folders-ai-alt-text' ); ?></label>
						</th>
						<td>
							<input type="password" id="medifoai_openai_api_key" name="<?php echo esc_attr( self::OPTION_API_KEY ); ?>" value="" class="regular-text" autocomplete="off" placeholder="<?php echo esc_attr( $masked ); ?>" />
							<?php if ( '' !== $masked ) : ?>
								<p class="description">
									<?php
									echo esc_html(
										sprintf(
											/* translators: %s: masked preview of the saved API key. */
											__( 'A key is saved (%s). Leave this field blank to keep it, or paste a new key to replace it.', 'media-folders-ai-alt-text' ),
											$masked
										)
									);
									?>
								</p>
								<p>
									<label>
										<input type="checkbox" name="medifoai_remove_api_key" value="1" />
										<?php echo esc_html__( 'Remove the saved API key', 'media-folders-ai-alt-text' ); ?>
									</label>
								</p>
							<?php else : ?>
								<p class="description"><?php echo esc_html__( 'Paste your OpenAI API key. It is stored in your site database and is never shown in full again.', 'media-folders-ai-alt-text' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php echo esc_html__( 'AI model', 'media-folders-ai-alt-text' ); ?></th>
						<td>
							<code><?php echo esc_html( self::MODEL ); ?></code>
							<p class="description"><?php echo esc_html__( 'Alt text is generated through the WordPress AI Client when a provider is configured for it (WordPress 7.0+); otherwise OpenAI gpt-4o-mini is called with your own API key below.', 'media-folders-ai-alt-text' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="medifoai_auto_generate_on_upload"><?php echo esc_html__( 'Auto-generate on upload', 'media-folders-ai-alt-text' ); ?></label>
						</th>
						<td>
							<label>
								<input type="checkbox" id="medifoai_auto_generate_on_upload" name="<?php echo esc_attr( self::OPTION_AUTO ); ?>" value="1" <?php checked( (bool) get_option( self::OPTION_AUTO, false ) ); ?> />
								<?php echo esc_html__( 'Automatically generate alt text for each new image that is uploaded without any.', 'media-folders-ai-alt-text' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="medifoai_alt_text_language"><?php echo esc_html__( 'Alt text language', 'media-folders-ai-alt-text' ); ?></label>
						</th>
						<td>
							<select id="medifoai_alt_text_language" name="<?php echo esc_attr( self::OPTION_LANG ); ?>">
								<?php
								$current_lang = (string) get_option( self::OPTION_LANG, 'en' );
								foreach ( self::get_languages() as $code => $name ) :
									?>
									<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $current_lang, $code ); ?>><?php echo esc_html( $name ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
			<hr />
			<h2><?php echo esc_html__( 'About the external service', 'media-folders-ai-alt-text' ); ?></h2>
			<p>
				<?php echo esc_html__( 'When you click "Generate alt text", run the bulk tool, or enable auto-generation on upload, the image is sent to an AI service together with a short text prompt, and the returned description is saved as the image alt text. On WordPress 7.0+, the built-in WordPress AI Client is used when a provider is configured for it; otherwise the image file URL is sent to the OpenAI API (api.openai.com) with your own API key, and usage is billed to your own OpenAI account according to OpenAI pricing. No data is sent at any other time.', 'media-folders-ai-alt-text' ); ?>
			</p>
			<p>
				<a href="https://openai.com/policies/terms-of-use" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'OpenAI Terms of Use', 'media-folders-ai-alt-text' ); ?></a>
				|
				<a href="https://openai.com/policies/privacy-policy" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'OpenAI Privacy Policy', 'media-folders-ai-alt-text' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Render the bulk tool page (Media → AI Alt Text).
	 */
	public function render_bulk_page() {
		if ( ! current_user_can( 'upload_files' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'media-folders-ai-alt-text' ) );
		}
		$missing_count = count( $this->get_missing_alt_ids() );
		$has_key       = $this->has_ai_provider();
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'AI Alt Text', 'media-folders-ai-alt-text' ); ?></h1>
			<?php if ( ! $has_key ) : ?>
				<div class="notice notice-warning">
					<p>
						<?php
						echo wp_kses(
							sprintf(
								/* translators: %s: settings page URL. */
								__( 'No AI provider is available yet. Add an OpenAI API key under <a href="%s">Media → AI Alt Text Settings</a> — or, on WordPress 7.0+, configure an AI provider for the WordPress AI Client — to enable generation.', 'media-folders-ai-alt-text' ),
								esc_url( admin_url( 'upload.php?page=medifoai-ai-settings' ) )
							),
							array( 'a' => array( 'href' => array() ) )
						);
						?>
					</p>
				</div>
			<?php endif; ?>
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %d: number of images missing alt text. */
						__( '%d image(s) in your Media Library are missing alt text.', 'media-folders-ai-alt-text' ),
						$missing_count
					)
				);
				?>
			</p>
			<p>
				<button type="button" id="medifoai-bulk-generate" class="button button-primary" <?php disabled( ! $has_key || 0 === $missing_count ); ?>>
					<?php echo esc_html__( 'Generate for all missing', 'media-folders-ai-alt-text' ); ?>
				</button>
				<span id="medifoai-bulk-status" aria-live="polite"></span>
			</p>
			<div id="medifoai-bulk-progress-wrap" style="display:none; max-width:520px;">
				<div style="background:#dcdcde; height:16px; border-radius:8px; overflow:hidden;">
					<div id="medifoai-bulk-progress" style="background:#2271b1; height:16px; width:0%;"></div>
				</div>
				<p id="medifoai-bulk-progress-text"></p>
			</div>
			<ul id="medifoai-bulk-log" style="color:#b32d2e;"></ul>
			<p class="description">
				<?php echo esc_html__( 'Generation runs in small batches. If the AI service rejects the request or rate-limits it, the run stops and the error is shown above. Each image is sent to the AI service only when this tool runs.', 'media-folders-ai-alt-text' ); ?>
			</p>
		</div>
		<?php
	}
}
