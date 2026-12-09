<?php
/**
 * Test double only (#364): two AI providers registered in WordPress core's own AI client registry, as provider plugins
 * register them, so core's Settings → Connectors lists each with a key setting. Each makes a fixed image and alt text,
 * or fails, as a test sets its $mode. Never loaded outside the test suite.
 *
 * @package AIWithMe
 */

use WordPress\AiClient\Files\DTO\File;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\DTO\ModelMessage;
use WordPress\AiClient\Providers\Contracts\ModelMetadataDirectoryInterface;
use WordPress\AiClient\Providers\Contracts\ProviderAvailabilityInterface;
use WordPress\AiClient\Providers\Contracts\ProviderInterface;
use WordPress\AiClient\Providers\DTO\ProviderMetadata;
use WordPress\AiClient\Providers\Enums\ProviderTypeEnum;
use WordPress\AiClient\Providers\Http\Enums\RequestAuthenticationMethod;
use WordPress\AiClient\Providers\Http\Exception\ClientException;
use WordPress\AiClient\Providers\Models\Contracts\ModelInterface;
use WordPress\AiClient\Providers\Models\DTO\ModelConfig;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\DTO\SupportedOption;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use WordPress\AiClient\Providers\Models\Enums\OptionEnum;
use WordPress\AiClient\Providers\Models\ImageGeneration\Contracts\ImageGenerationModelInterface;
use WordPress\AiClient\Providers\Models\TextGeneration\Contracts\TextGenerationModelInterface;
use WordPress\AiClient\Results\DTO\Candidate;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;
use WordPress\AiClient\Results\DTO\TokenUsage;
use WordPress\AiClient\Results\Enums\FinishReasonEnum;

/** A test provider: an API key provider, so its connector's key setting is connectors_ai_<id>_api_key. */
abstract class Aiwm_Test_Ai_Base implements ProviderInterface {

	/** The words a provider's own error carries; they must never reach a reply. */
	public const LEAK = 'provider says: invalid key sk-test-1234567890';

	/** The alt text the first provider answers with. */
	public const ALT = '"A red garage door at dawn, seen from the driveway, with a long alt text that runs well past the one hundred and twenty five character limit."';

	/** Each prompt either provider was sent, as "<provider id> text|image: <prompt>", shared by both. */
	public static array $prompts = array();

	public static function metadata(): ProviderMetadata {
		return new ProviderMetadata( static::ID, static::NAME, ProviderTypeEnum::cloud(), null, RequestAuthenticationMethod::apiKey() );
	}

	public static function model( string $model_id, ?ModelConfig $model_config = null ): ModelInterface {
		return new Aiwm_Test_Ai_Model( static::class, static::model_metadata(), $model_config ?? new ModelConfig() );
	}

	public static function availability(): ProviderAvailabilityInterface {
		return new class() implements ProviderAvailabilityInterface {
			public function isConfigured(): bool {
				return true;
			}
		};
	}

	public static function modelMetadataDirectory(): ModelMetadataDirectoryInterface {
		return new class( static::class ) implements ModelMetadataDirectoryInterface {
			public function __construct( private string $provider ) {}
			public function listModelMetadata(): array {
				return array( $this->provider::model_metadata() );
			}
			public function hasModelMetadata( string $model_id ): bool {
				return 'aiwm-test-model' === $model_id;
			}
			public function getModelMetadata( string $model_id ): ModelMetadata {
				return $this->provider::model_metadata();
			}
		};
	}

	/** One model, with every option; image generation unless $mode is 'text-only'. */
	public static function model_metadata(): ModelMetadata {
		$can = 'text-only' === static::$mode ? array( CapabilityEnum::textGeneration() ) : array( CapabilityEnum::textGeneration(), CapabilityEnum::imageGeneration() );
		return new ModelMetadata( 'aiwm-test-model', 'AIWM Test Model', $can, array_map( static fn( $v ) => new SupportedOption( OptionEnum::from( $v ) ), OptionEnum::getValues() ) );
	}
}

/** The first test provider, aiwm-test. The one every single-provider test connects. */
final class Aiwm_Test_Ai_Provider extends Aiwm_Test_Ai_Base {

	public const ID      = 'aiwm-test';
	public const NAME    = 'AIWM Test AI';
	public const SETTING = 'connectors_ai_aiwm_test_api_key';

	/**
	 * What the model does: 'image' makes one, 'text-only' makes no images, 'error' fails the image and 'text-error' the
	 * alt text as a provider refusing would, with HTTP status $status.
	 */
	public static string $mode = 'image';

	/** The HTTP status a refusal carries; core's AI client puts it in its WP_Error's data. */
	public static int $status = 401;

	/** What the model answers now; a test may change it. */
	public static string $alt = self::ALT;
}

/** The second test provider, aiwm-test-two, connected after the first: Connectors lists it second. */
final class Aiwm_Test_Ai_Provider_Two extends Aiwm_Test_Ai_Base {

	public const ID      = 'aiwm-test-two';
	public const NAME    = 'AIWM Test AI Two';
	public const SETTING = 'connectors_ai_aiwm_test_two_api_key';

	/** As Aiwm_Test_Ai_Provider::$mode. */
	public static string $mode = 'image';

	/** As Aiwm_Test_Ai_Provider::$status. */
	public static int $status = 401;

	/** What the model answers now. */
	public static string $alt = 'A blue garage door, from the second provider.';
}

/** A test provider's model. */
final class Aiwm_Test_Ai_Model implements ModelInterface, ImageGenerationModelInterface, TextGenerationModelInterface {

	/**
	 * @param class-string<Aiwm_Test_Ai_Base> $provider Its provider.
	 * @param ModelMetadata                   $meta     Its metadata.
	 * @param ModelConfig                     $config   Its config.
	 */
	public function __construct( private string $provider, private ModelMetadata $meta, private ModelConfig $config ) {}

	public function metadata(): ModelMetadata {
		return $this->meta;
	}

	public function providerMetadata(): ProviderMetadata {
		return $this->provider::metadata();
	}

	public function setConfig( ModelConfig $config ): void {
		$this->config = $config;
	}

	public function getConfig(): ModelConfig {
		return $this->config;
	}

	public function generateImageResult( array $prompt ): GenerativeAiResult {
		Aiwm_Test_Ai_Base::$prompts[] = $this->provider::ID . ' image: ' . $prompt[0]->getParts()[0]->getText() . ' (' . $this->config->getOutputMediaOrientation()?->value . ')';
		if ( 'error' === $this->provider::$mode ) {
			throw new ClientException( Aiwm_Test_Ai_Base::LEAK, $this->provider::$status ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
		return $this->result( new MessagePart( File::fromBase64( base64_encode( (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/pixel.png' ) ), 'image/png' ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	public function generateTextResult( array $prompt ): GenerativeAiResult {
		Aiwm_Test_Ai_Base::$prompts[] = $this->provider::ID . ' text: ' . $prompt[0]->getParts()[0]->getText();
		if ( 'text-error' === $this->provider::$mode ) {
			throw new ClientException( Aiwm_Test_Ai_Base::LEAK, $this->provider::$status ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
		return $this->result( new MessagePart( $this->provider::$alt ) );
	}

	private function result( MessagePart $part ): GenerativeAiResult {
		return new GenerativeAiResult( 'aiwm-test-result', array( new Candidate( new ModelMessage( array( $part ) ), FinishReasonEnum::stop() ) ), new TokenUsage( 0, 0, 0 ), $this->providerMetadata(), $this->meta );
	}
}
