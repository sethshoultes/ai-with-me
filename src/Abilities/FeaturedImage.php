<?php
/**
 * A new draft's featured image and its alt text, made on the spot by the site's own AI (#364).
 *
 * @package AIWithMe
 */

namespace AIWithMe\Abilities;

use AIWithMe\Connection;
use AIWithMe\Features;
use AIWithMe\OAuth\RateLimit;
use AIWithMe\Plugin;
use WordPress\AiClient\AiClient;
use WordPress\AiClient\Files\Enums\MediaOrientationEnum;
use WordPress\AiClient\Providers\Models\DTO\ModelRequirements;
use WordPress\AiClient\Providers\Models\DTO\RequiredOption;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use WordPress\AiClient\Providers\Models\Enums\OptionEnum;
use WP_Error;
use WP_Post;

defined( 'ABSPATH' ) || exit;

final class FeaturedImage {

	/** The draft's post meta naming the image made for it, so Undo of the draft deletes that image too. */
	public const META = '_aiwm_featured_image';

	/**
	 * Makes one landscape image and one sentence of alt text with the key connected in Settings → Connectors, through
	 * WordPress core's AI client only (never a key or service of ours), adds it to the Media Library as the draft's
	 * featured image and records it on the draft.
	 *
	 * @param WP_Post $post The new draft.
	 * @return string|WP_Error The image's alt text, or a plain reason, never the provider's own words.
	 */
	public static function make( WP_Post $post ): string|WP_Error {
		list( $max, $window ) = RateLimit::LIMITS['ai_image'];
		$connected            = SiteAi::connected();
		$why                  = match ( true ) {
			! function_exists( 'wp_ai_client_prompt' ) || ! function_exists( 'wp_supports_ai' ) || ! wp_supports_ai() => __( 'this WordPress has no AI support.', 'ai-with-me' ),
			array() === $connected => __( 'no AI provider is connected in Settings → Connectors.', 'ai-with-me' ),
			! current_user_can( 'upload_files' ) => __( 'you may not add images to the Media Library.', 'ai-with-me' ),
			! self::app_may_add_images() => __( 'this app isn\'t allowed to add images.', 'ai-with-me' ),
			default => '',
		};
		if ( '' !== $why ) {
			return self::none( $why );
		}
		$about  = wp_trim_words( wp_strip_all_tags( '' !== $post->post_excerpt ? $post->post_excerpt : $post->post_content ), 40, '' );
		$prompt = sprintf( 'A landscape image for a blog post titled "%1$s". The post: %2$s No words, letters or logos in the image.', $post->post_title, $about );
		// Each connected provider that can make a landscape image, in Connectors' order: core's unpinned prompt picks one and never tries another.
		$images = array_filter( array_keys( $connected ), static fn( $id ) => self::makes_images( (string) $id ) );
		if ( array() === $images ) {
			return self::none( __( 'the AI provider connected in Settings → Connectors cannot make images.', 'ai-with-me' ) );
		}
		if ( RateLimit::record( 'ai_image', (string) get_current_user_id(), $window ) > $max ) { // One attempt per draft, however many providers it tries.
			/* translators: %d: how many AI images a person may make in an hour. */
			return self::none( sprintf( __( 'this hour\'s limit of %d AI images is used up. Try again later.', 'ai-with-me' ), $max ) );
		}
		foreach ( $images as $id ) { // The alt text and the image from the same provider; on a refusal, the next one.
			$alt  = wp_ai_client_prompt( $prompt )->using_provider( $id )->using_system_instruction( 'Reply with only one sentence of alt text, under 125 characters, describing the subject of the image this prompt asks for.' )->generate_text();
			$file = is_wp_error( $alt ) ? $alt : wp_ai_client_prompt( $prompt )->using_provider( $id )->as_output_media_orientation( MediaOrientationEnum::landscape() )->generate_image();
			if ( ! is_wp_error( $file ) ) {
				break;
			}
		}
		if ( is_wp_error( $file ) ) {
			return self::none( self::refused( $file ) ); // The last provider's reason.
		}
		$alt   = trim( sanitize_text_field( $alt ), ' "\'' );
		$b64   = $file->getBase64Data();
		$saved = Media::add(
			array(
				'alt'      => mb_strlen( $alt ) <= 125 ? $alt : rtrim( (string) preg_replace( '/\S*$/u', '', mb_substr( $alt, 0, 126 ) ), ' ,;:-' ), // At the last word's end within 125 characters.
				'post_id'  => $post->ID,
				'featured' => true,
			) + ( null === $b64 ? array( 'url' => (string) $file->getUrl() ) : array(
				'data_base64' => $b64,
				'filename'    => sanitize_title( $post->post_title ) . '-featured',
			) )
		);
		if ( is_wp_error( $saved ) ) {
			// A failure after the file was stored leaves it attached to the draft, which no app knows of yet: only ours can be.
			foreach ( get_children( 'post_type=attachment&fields=ids&post_parent=' . $post->ID ) as $stored ) {
				wp_delete_attachment( (int) $stored, true );
			}
			return self::none( __( 'it could not be saved.', 'ai-with-me' ) );
		}
		update_post_meta( $post->ID, self::META, $saved['id'] );
		return $saved['alt'];
	}

	/** The no-image answer: "No featured image: <reason>". */
	public static function none( string $why ): WP_Error {
		/* translators: %s: why no featured image was made. */
		return new WP_Error( 'no_featured_image', sprintf( __( 'No featured image: %s', 'ai-with-me' ), $why ) );
	}

	/** Whether provider $id has a model for landscape images, from model metadata only; false on a core without these classes. */
	private static function makes_images( string $id ): bool {
		if ( ! class_exists( AiClient::class ) || ! class_exists( ModelRequirements::class ) || ! class_exists( RequiredOption::class ) || ! method_exists( AiClient::defaultRegistry(), 'findProviderModelsMetadataForSupport' ) ) {
			return false;
		}
		try { // Core's is_supported_for_image_generation() ignores using_provider() (php-ai-client ModelResolver::isSupported, 7.2 lines 249-263), hence its registry.
			return array() !== AiClient::defaultRegistry()->findProviderModelsMetadataForSupport( $id, new ModelRequirements( array( CapabilityEnum::imageGeneration() ), array( new RequiredOption( OptionEnum::outputMediaOrientation(), MediaOrientationEnum::landscape() ) ) ) );
		} catch ( \Throwable $e ) {
			return false; // A provider the AI client doesn't know.
		}
	}

	/** Whether the app signed in is served add-image, as its tool list decides (Features::served_names()); in-process, no app. */
	private static function app_may_add_images(): bool {
		global $wpdb;
		$c = Connection::current();
		if ( null === $c ) {
			return true; // No app (a cookie login, or an Application Password through core's abilities REST): a signed-in person acting for themselves; upload_files and the cap still apply.
		}
		$approved = json_decode( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT abilities FROM %i WHERE id = %d', $wpdb->prefix . Plugin::PREFIX . 'grants', $c['grant_id'] ) ), true ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return is_array( $approved ) && in_array( Media::NAME, Features::served_names( $approved ), true );
	}

	/** Core's AI client error, by its HTTP status or its kind only: its message can carry the provider's own words. */
	private static function refused( WP_Error $e ): string {
		$status = ( (array) $e->get_error_data() )['status'] ?? null;
		return match ( true ) {
			429 === $status                                 => __( 'your AI provider says this key\'s quota or rate limit is used up.', 'ai-with-me' ),
			404 === $status                                 => __( 'your AI provider couldn\'t find the model it was asked to use.', 'ai-with-me' ),
			'prompt_prevented' === $e->get_error_code()     => __( 'AI is switched off on this site.', 'ai-with-me' ),
			'prompt_network_error' === $e->get_error_code() => __( 'the AI provider could not be reached.', 'ai-with-me' ),
			'prompt_client_error' === $e->get_error_code()  => __( 'the AI provider refused the request.', 'ai-with-me' ),
			'prompt_upstream_server_error' === $e->get_error_code() => __( 'the AI provider had an error.', 'ai-with-me' ),
			default                                         => __( 'the AI provider could not make it.', 'ai-with-me' ),
		};
	}
}
