<?php
/**
 * The feature registry: core's default features, add-on features, refusals and the served rule.
 *
 * @package AIWithMe
 */

use AIWithMe\Features;
use AIWithMe\Plugin;
use AIWithMe\ToolsFile;

class FeaturesTest extends WP_UnitTestCase {

	use Aiwm_Feature_Fixtures;

	public function tear_down(): void {
		$this->restore_registry();
		parent::tear_down();
	}

	/** @return array<string,array> The shipped tools file's tools by name. */
	private static function shipped(): array {
		$file = json_decode( (string) file_get_contents( Plugin::tools_file_path() ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return array_column( $file['tools'], null, 'name' );
	}

	/** @return string[] Names of abilities registered under the given categories. */
	private static function in_categories( array $categories ): array {
		$names = array();
		foreach ( wp_get_abilities() as $ability ) {
			if ( in_array( $ability->get_category(), $categories, true ) ) {
				$names[] = $ability->get_name();
			}
		}
		return $names;
	}

	private static function assert_matches_file( array $defs ): void {
		foreach ( $defs as $name => $def ) {
			$ability = wp_get_ability( $name );
			self::assertNotNull( $ability, $name );
			self::assertSame( Features::category( $def['feature'] ), $ability->get_category(), $name );
			self::assertSame( $def['label'], $ability->get_label(), $name );
			self::assertSame( $def['description'], $ability->get_description(), $name );
			self::assertEquals( $def['input_schema'], $ability->get_input_schema(), $name );
			self::assertEquals( $def['output_schema'], $ability->get_output_schema(), $name );
			self::assertEquals( $def['annotations'], $ability->get_meta()['annotations'], $name );
			self::assertFalse( $ability->get_meta()['show_in_rest'] ?? false, $name . ' stays out of wp-abilities/v1' );
		}
	}

	public function test_registered_abilities_match_tools_file_exactly(): void {
		$file = json_decode( (string) file_get_contents( Plugin::tools_file_path() ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$this->assertSame( Features::RESERVED_IDS, $file['features'] );
		$categories = array_map( array( Features::class, 'category' ), Features::RESERVED_IDS );
		foreach ( $categories as $category ) {
			$this->assertTrue( wp_has_ability_category( $category ), $category );
		}
		$this->assertFalse( wp_has_ability_category( 'ai-with-me' ), 'The single v1 category is gone.' );
		$this->assertEqualSets( array_keys( self::shipped() ), self::in_categories( $categories ) );
		self::assert_matches_file( self::shipped() );
	}

	public function test_default_features_use_the_documented_split(): void {
		$split = array_map( static fn( $t ) => $t['feature'], self::shipped() );
		$this->assertSame(
			array(
				'ai-with-me/site-info'      => 'read',
				'ai-with-me/list-posts'     => 'read',
				'ai-with-me/get-post'       => 'read',
				'ai-with-me/create-post'    => 'drafts',
				'ai-with-me/update-post'    => 'drafts',
				'ai-with-me/set-terms'      => 'terms',
				'ai-with-me/add-image'      => 'images',
				'ai-with-me/publish-post'   => 'publish',
				'ai-with-me/unpublish-post' => 'publish',
				'ai-with-me/get-settings'   => 'settings',
				'ai-with-me/update-setting' => 'settings',
			),
			$split
		);
	}

	public function test_registration_from_an_addon_file_matches_that_file(): void {
		$this->assertTrue( $this->add_feature( self::addon_feature() ) );
		$defs = ToolsFile::read( self::fixture( 'valid.tools.json' ) )['tools'];
		$this->assertEqualSets( array_keys( $defs ), self::in_categories( array( 'ai-with-me-notes' ) ) );
		self::assert_matches_file( $defs );
	}

	public function test_core_features_are_on_and_served_only_when_approved(): void {
		$all = array_keys( self::shipped() );
		// Settings (#177) starts off and is never approved at connect: its tools come only through a grant's gate.
		$this->assertEqualSets( array_values( array_diff( $all, Features::settings_tools() ) ), Features::served_names( self::approve( $all ) ) );
		$this->switch_feature( 'settings', true );
		$this->assertSame( array(), array_intersect( Features::settings_tools(), Features::served_names( self::approve( $all ) ) ), 'not even switched on' );
		$this->assertSame( array(), Features::served_names( self::approve( array() ) ) );
		$this->assertSame( array( 'ai-with-me/get-post' ), Features::served_names( self::approve( array( 'ai-with-me/get-post', 'acme/unknown' ) ) ) );
	}

	public function test_addon_feature_is_off_until_switched_on_and_off_again_at_once(): void {
		$this->add_feature( self::addon_feature() );
		$approved = array( 'acme/remember', 'acme/forget' );
		$this->assertTrue( wp_has_ability( 'acme/remember' ), 'registered even while off' );
		$this->assertFalse( Features::is_on( 'notes' ) );
		$this->assertSame( array(), Features::served_names( self::approve( $approved ) ) );

		$this->switch_feature( 'notes', true );
		$this->assertEqualSets( $approved, Features::served_names( self::approve( $approved ) ) );

		$this->switch_feature( 'notes', false );
		$this->assertSame( array(), Features::served_names( self::approve( $approved ) ) );
	}

	public function test_a_switched_off_core_feature_is_unserved(): void {
		$this->snapshot_registry();
		$this->switch_feature( 'drafts', false );
		$served = Features::served_names( self::approve( array_keys( self::shipped() ) ) );
		$this->assertNotContains( 'ai-with-me/create-post', $served );
		$this->assertNotContains( 'ai-with-me/update-post', $served );
		$this->assertContains( 'ai-with-me/get-post', $served );
	}

	public function test_an_addon_asking_to_start_on_still_starts_off(): void {
		$this->add_feature( self::addon_feature( array( 'default_on' => true ) ) );
		$this->assertFalse( Features::is_on( 'notes' ) );
		$this->assertSame( array(), Features::served_names( self::approve( array( 'acme/remember' ) ) ) );
	}

	public function test_ability_registered_outside_the_contract_is_never_served(): void {
		$this->register_outside( 'acme/outsider', 'ai-with-me-read' );
		$this->assertTrue( wp_has_ability( 'acme/outsider' ) );
		$this->assertNotContains(
			'acme/outsider',
			Features::served_names(
				array(
					array(
						'provider'    => plugin_basename( Plugin::FILE ),
						'feature'     => 'read',
						'name'        => 'acme/outsider',
						'destructive' => false,
					),
				)
			)
		);
	}

	public function test_impostor_registered_first_keeps_the_tool_unserved(): void {
		$this->register_outside( 'acme/remember', 'ai-with-me-read' );
		$this->setExpectedIncorrectUsage( 'AIWithMe\Features::register_abilities' );
		$this->add_feature( self::addon_feature() );
		$this->switch_feature( 'notes', true );

		$served = Features::served_names( self::approve( array( 'acme/remember', 'acme/forget' ) ) );
		$this->assertSame( array( 'acme/forget' ), $served );
	}

	public function test_impostor_registered_after_ours_was_unregistered_is_not_served(): void {
		$this->add_feature( self::addon_feature() );
		$this->switch_feature( 'notes', true );
		$this->assertContains( 'acme/remember', Features::served_names( self::approve( array( 'acme/remember' ) ) ) );

		wp_unregister_ability( 'acme/remember' );
		$this->register_outside( 'acme/remember', 'ai-with-me-notes' );
		$this->assertNotContains( 'acme/remember', Features::served_names( self::approve( array( 'acme/remember' ) ) ) );
	}

	public function test_duplicate_feature_id_keeps_the_first_and_names_both_plugins(): void {
		$this->assertTrue( $this->add_feature( self::addon_feature() ) );
		$second = self::addon_feature(
			array(
				'label'      => 'Second notes',
				'tools_file' => self::fixture( 'other.tools.json' ),
				'tools'      => array( 'acme/jot' => self::handlers() ),
			)
		);
		$this->assertFalse( $this->add_feature( $second, 'other-addon' ) );
		$this->assertSame( 'Notes', self::registry( 'features' )['notes']['label'] ?? null );
		$this->assertFalse( wp_has_ability( 'acme/jot' ) );
		$problems = $this->new_problems();
		$this->assertCount( 1, $problems );
		$this->assertStringContainsString( 'Example Add-on', $problems[0] );
		$this->assertStringContainsString( 'Other Add-on', $problems[0] );
		$this->assertStringContainsString( '"notes"', $problems[0] );
	}

	public function test_duplicate_tool_name_keeps_the_first_and_names_both_plugins(): void {
		$this->assertTrue( $this->add_feature( self::addon_feature() ) );
		$second = array(
			'id'         => 'jots',
			'tools_file' => self::fixture( 'other.tools.json' ),
			'tools'      => array( 'acme/remember' => self::handlers() ),
		) + self::addon_feature();
		$this->assertFalse( $this->add_feature( $second, 'other-addon' ) );
		$this->assertArrayNotHasKey( 'jots', self::registry( 'features' ) );
		$problems = $this->new_problems();
		$this->assertCount( 1, $problems );
		$this->assertStringContainsString( 'Example Add-on', $problems[0] );
		$this->assertStringContainsString( 'Other Add-on', $problems[0] );
		$this->assertStringContainsString( '"acme/remember"', $problems[0] );
	}

	public static function reserved_claims(): array {
		return array(
			'a default feature id'   => array(
				array(
					'id'         => 'read',
					'tools_file' => self::fixture( 'reserved-id.tools.json' ),
					'tools'      => array( 'acme/look' => self::handlers() ),
				),
				'"read"',
			),
			'the ai-with-me/ prefix' => array(
				array(
					'tools_file' => self::fixture( 'reserved-prefix.tools.json' ),
					'tools'      => array( 'ai-with-me/remember' => self::handlers() ),
				),
				'"ai-with-me/remember"',
			),
		);
	}

	/** @dataProvider reserved_claims */
	public function test_a_reserved_claim_is_refused_with_a_notice_naming_the_plugin( array $more, string $named ): void {
		$this->assertFalse( $this->add_feature( self::addon_feature( $more ) ) );
		$this->assertFalse( wp_has_ability( 'ai-with-me/remember' ) );
		$this->assertFalse( wp_has_ability( 'acme/look' ) );
		$problems = $this->new_problems();
		$this->assertCount( 1, $problems );
		$this->assertStringContainsString( 'reserved for AI With Me', $problems[0] );
		$this->assertStringContainsString( $named, $problems[0] );
		$this->assertStringContainsString( 'Example Add-on', $problems[0] );
	}

	public function test_registration_after_the_action_has_run_is_refused(): void {
		$this->snapshot_registry();
		$this->assertTrue( self::registry( 'fired' ), 'the action has already run in this request' );
		$this->assertFalse( $this->register_from( 'example-addon', self::addon_feature() ) );
		$this->assertArrayNotHasKey( 'notes', self::registry( 'features' ) );
		$problems = $this->new_problems();
		$this->assertCount( 1, $problems );
		$this->assertStringContainsString( 'Example Add-on', $problems[0] );
		$this->assertStringContainsString( 'outside the aiwm_register_features action', $problems[0] );
	}

	public function test_a_newer_contract_is_refused_with_a_notice(): void {
		$this->assertFalse( $this->add_feature( self::addon_feature( array( 'contract' => Features::CONTRACT + 1 ) ) ) );
		$this->assertFalse( wp_has_ability( 'acme/remember' ) );
		$problems = $this->new_problems();
		$this->assertCount( 1, $problems );
		$this->assertStringContainsString( 'Example Add-on needs a newer version of AI With Me', $problems[0] );

		// The control: the current contract is accepted.
		$this->assertTrue( $this->add_feature( self::addon_feature() ) );
	}

	public static function invalid_features(): array {
		return array(
			'no contract'         => array( array( 'contract' => null ), 'contract version' ),
			'bad id'              => array( array( 'id' => 'Notes!' ), 'lowercase' ),
			'no consent'          => array( array( 'consent' => ' ' ), 'no consent' ),
			'missing handler'     => array( array( 'tools' => array( 'acme/remember' => self::handlers() ) ), 'handlers do not match' ),
			'extra handler'       => array( array( 'tools' => self::addon_feature()['tools'] + array( 'acme/extra' => self::handlers() ) ), 'handlers do not match' ),
			'uncallable handler'  => array( array( 'tools' => array( 'acme/remember' => array( 'execute_callback' => 'no_such_function' ) ) ), 'execute_callback' ),
			'broken tools file'   => array( array( 'tools_file' => self::fixture( 'missing-label.tools.json' ) ), "missing 'label'" ),
			'no tools in file'    => array( array( 'id' => 'ping' ), 'handlers do not match' ),
			'non-bool default_on' => array( array( 'default_on' => 'yes' ), 'default_on' ),
		);
	}

	/** @dataProvider invalid_features */
	public function test_an_invalid_feature_is_refused_whole( array $more, string $why ): void {
		$this->assertFalse( $this->add_feature( self::addon_feature( $more ) ) );
		$this->assertFalse( wp_has_ability( 'acme/remember' ) );
		$this->assertFalse( wp_has_ability( 'acme/forget' ) );
		$problems = $this->new_problems();
		$this->assertCount( 1, $problems );
		$this->assertStringContainsString( $why, $problems[0] );
	}

	public static function broken_tools_files(): array {
		return array(
			'missing file'                      => array( 'does-not-exist.tools.json', 'missing or unreadable' ),
			'version 2'                         => array( 'version-2.tools.json', 'version 1' ),
			'no features list'                  => array( 'missing-features.tools.json', 'features list' ),
			'tool in an unlisted feature'       => array( 'unknown-feature.tools.json', 'features list does not have' ),
			'duplicate name'                    => array( 'duplicate.tools.json', 'duplicate tool name' ),
			'missing label'                     => array( 'missing-label.tools.json', "missing 'label'" ),
			'input_schema type array'           => array( 'array-schema.tools.json', 'object schema' ),
			'input_schema open additionalProps' => array( 'open-schema.tools.json', 'object schema' ),
		);
	}

	/** @dataProvider broken_tools_files */
	public function test_a_broken_tools_file_fails_as_a_whole( string $fixture, string $why ): void {
		$read = ToolsFile::read( self::fixture( $fixture ) );
		$this->assertIsString( $read );
		$this->assertStringContainsString( $why, $read );
	}

	public function test_core_registers_first_then_fires_the_action_before_any_category(): void {
		$this->snapshot_registry();
		$this->assertSame( PHP_INT_MIN, has_action( 'wp_abilities_api_categories_init', array( Features::class, 'fire' ) ) );
		$this->assertGreaterThan( PHP_INT_MIN, has_action( 'wp_abilities_api_categories_init', array( Features::class, 'register_categories' ) ) );

		// Run the whole registration again from the start, as a fresh request would.
		self::registry( 'fired', false, true );
		self::registry( 'features', array(), true );
		$seen  = null;
		$addon = function () use ( &$seen ) {
			$seen = array_keys( self::registry( 'features' ) );
			$this->register_from( 'example-addon', self::addon_feature() );
		};
		add_action( Features::ACTION, $addon );
		self::fire_in_its_hook();
		remove_action( Features::ACTION, $addon );

		$this->assertSame( Features::RESERVED_IDS, $seen, 'core\'s four features are registered before the action' );
		$this->assertArrayHasKey( 'notes', self::registry( 'features' ), 'an add-on registering inside the action is accepted' );
		$this->assertFalse( self::registry( 'open' ), 'the window closes after the action' );
	}

	public static function passed_plugin_files(): array {
		return array(
			'another plugin\'s file'          => array( self::fixture( 'plugins/other-addon.php' ) ),
			'a stub "AI With Me" plugin file' => array( dirname( __DIR__ ) . '/fixtures/stub-plugin/ai-with-me.php' ),
			'AI With Me\'s own file'          => array( Plugin::FILE ),
		);
	}

	/** @dataProvider passed_plugin_files */
	public function test_the_provider_is_the_calling_plugin_whatever_file_is_passed( string $file ): void {
		$this->assertTrue( $this->add_feature( self::addon_feature( array( 'plugin' => $file ) ) ) );
		$this->assertSame( 'Example Add-on', self::registry( 'features' )['notes']['plugin_name'] );
		$this->assertFalse( self::registry( 'features' )['notes']['core'] );
	}

	public static function plugin_kinds(): array {
		return array(
			'a directory plugin'   => array( 'example-addon', 'Example Add-on' ),
			'a single-file plugin' => array( 'other-addon', 'Other Add-on' ),
			'a must-use plugin'    => array( 'mu-addon', 'Must-use Add-on' ),
		);
	}

	/** @dataProvider plugin_kinds */
	public function test_each_kind_of_plugin_is_named_from_its_own_header( string $slug, string $name ): void {
		$this->assertTrue( $this->add_feature( self::addon_feature(), $slug ) );
		$this->assertSame( $name, self::registry( 'features' )['notes']['plugin_name'] );
	}

	public function test_a_caller_that_is_not_an_active_plugin_is_refused(): void {
		$this->assertFalse( $this->add_feature( self::addon_feature(), 'example-addon', false ) );
		// Called from core's own directory (this test file sits inside it): it maps to core, which is refused too.
		self::registry( 'open', true, true );
		$from_core = Features::register( self::addon_feature() );
		self::registry( 'open', false, true );
		$this->assertFalse( $from_core );
		$this->assertArrayNotHasKey( 'notes', self::registry( 'features' ) );
		$problems = $this->new_problems();
		$this->assertCount( 2, $problems );
		foreach ( $problems as $problem ) {
			$this->assertStringContainsString( 'not added from an active plugin', $problem );
		}

		// The control: the same plugin, active, is accepted.
		$this->assertTrue( $this->add_feature( self::addon_feature() ) );
	}

	public function test_fire_does_nothing_outside_its_hook(): void {
		$this->snapshot_registry();
		self::registry( 'fired', false, true );
		self::registry( 'features', array(), true );
		Features::fire();
		$this->assertFalse( self::registry( 'fired' ) );
		$this->assertSame( array(), self::registry( 'features' ) );
	}

	public function test_a_new_provider_of_the_same_id_starts_off_and_inherits_no_approval(): void {
		$this->add_feature( self::addon_feature() );
		$this->switch_feature( 'notes', true );
		$old = self::approve( array( 'acme/remember', 'acme/forget' ) );
		$this->assertEqualSets( array( 'acme/remember', 'acme/forget' ), Features::served_names( $old ) );

		// The first plugin goes away and another registers the same id and the same tool names.
		$this->forget_feature( 'notes' );
		$this->assertTrue( $this->add_feature( self::addon_feature(), 'other-addon' ) );
		$this->assertFalse( Features::is_on( 'notes' ), 'the old switch belongs to the old provider' );
		$this->assertSame( array(), Features::served_names( $old ) );

		$this->switch_feature( 'notes', true );
		$this->assertSame( array(), Features::served_names( $old ), 'an approval given to another plugin serves nothing' );
		// The control: approved for this provider, it is served.
		$this->assertEqualSets( array( 'acme/remember', 'acme/forget' ), Features::served_names( self::approve( array( 'acme/remember', 'acme/forget' ) ) ) );
	}

	public function test_a_tool_moved_to_another_feature_inherits_no_approval(): void {
		$this->add_feature( self::addon_feature() );
		$this->switch_feature( 'notes', true );
		$old = self::approve( array( 'acme/remember' ) );

		// The same plugin now offers the same tool name under another feature id.
		$this->forget_feature( 'notes' );
		$this->add_feature(
			self::addon_feature(
				array(
					'id'         => 'jots',
					'tools_file' => self::fixture( 'other.tools.json' ),
					'tools'      => array( 'acme/remember' => self::handlers() ),
				)
			)
		);
		$this->switch_feature( 'jots', true );
		$this->assertSame( array(), Features::served_names( $old ) );
		// The control: approved under its new feature, it is served.
		$this->assertSame( array( 'acme/remember' ), Features::served_names( self::approve( array( 'acme/remember' ) ) ) );
	}

	public function test_a_regular_plugin_in_a_mu_plugins_folder_is_not_the_must_use_plugin(): void {
		$this->add_feature( self::addon_feature(), 'mu-addon' );
		$this->assertSame( 'mu:aiwm-test-mu-addon.php|notes', Features::switch_key( 'notes' ) );
		$this->switch_feature( 'notes', true );
		$old = self::approve( array( 'acme/remember', 'acme/forget' ) );
		$this->assertCount( 2, Features::served_names( $old ) );

		// wp-content/plugins/mu-plugins/aiwm-test-mu-addon.php: the same relative name, a different plugin.
		$this->forget_feature( 'notes' );
		$this->assertTrue( $this->add_feature( self::addon_feature(), 'regular-in-mu-folder' ) );
		$this->assertSame( 'mu-plugins/aiwm-test-mu-addon.php|notes', Features::switch_key( 'notes' ) );
		$this->assertFalse( Features::is_on( 'notes' ), 'the must-use plugin\'s switch is not inherited' );
		$this->switch_feature( 'notes', true );
		$this->assertSame( array(), Features::served_names( $old ), 'nor its approvals' );
	}

	public function test_a_same_name_tool_from_another_plugin_under_another_id_inherits_no_approval(): void {
		$this->add_feature( self::addon_feature() );
		$this->switch_feature( 'notes', true );
		$old = self::approve( array( 'acme/remember' ) );

		$this->forget_feature( 'notes' );
		$jots = array(
			'id'         => 'jots',
			'tools_file' => self::fixture( 'other.tools.json' ),
			'tools'      => array( 'acme/remember' => self::handlers() ),
		);
		$this->assertTrue( $this->add_feature( self::addon_feature( $jots ), 'other-addon' ) );
		$this->switch_feature( 'jots', true );
		$this->assertSame( array(), Features::served_names( $old ) );
		$this->assertSame( array( 'acme/remember' ), Features::served_names( self::approve( array( 'acme/remember' ) ) ) );
	}

	public static function unattributable_callers(): array {
		return array(
			'a theme file'                        => array( 'theme-functions' ),
			'a must-use plugin in a subdirectory' => array( 'mu-sub' ),
		);
	}

	/** @dataProvider unattributable_callers */
	public function test_a_caller_that_is_no_plugin_is_refused_and_takes_no_name( string $slug ): void {
		$this->assertFalse( $this->add_feature( self::addon_feature(), $slug ) );
		$this->assertArrayNotHasKey( 'notes', self::registry( 'features' ) );
		$problems = $this->new_problems();
		$this->assertCount( 1, $problems );
		$this->assertStringContainsString( 'not added from an active plugin', $problems[0] );
		$this->assertStringNotContainsString( 'Must-use In Subfolder', $problems[0] );
	}

	public function test_a_folder_with_two_active_plugins_attributes_each_main_file_exactly(): void {
		$this->snapshot_registry();
		self::activate_plugin( 'twin-a' );
		$this->assertTrue( $this->add_feature( self::addon_feature(), 'twin-b' ) );
		$this->assertSame( 'Twin B', self::registry( 'features' )['notes']['plugin_name'] );
		$this->assertSame( 'aiwm-test-twin/twin-b.php|notes', Features::switch_key( 'notes' ) );

		// Another file in that folder could belong to either: refused rather than guessed.
		$this->forget_feature( 'notes' );
		$this->assertFalse( $this->add_feature( self::addon_feature(), 'twin-helper' ) );
		$this->assertStringContainsString( 'not added from an active plugin', $this->new_problems()[0] ?? '' );
	}

	public function test_another_file_in_a_folder_with_one_active_plugin_is_that_plugin(): void {
		$this->snapshot_registry();
		self::activate_plugin( 'twin-a' );
		$this->assertTrue( $this->add_feature( self::addon_feature(), 'twin-helper' ) );
		$this->assertSame( 'aiwm-test-twin/twin-a.php|notes', Features::switch_key( 'notes' ) );
	}

	public function test_a_tool_that_became_destructive_is_not_served_on_an_older_approval(): void {
		$this->add_feature( self::addon_feature() );
		$this->switch_feature( 'notes', true );
		$old = self::approve( array( 'acme/remember' ) );
		$this->assertFalse( $old[0]['destructive'] );

		$this->forget_feature( 'notes' );
		$this->add_feature( self::addon_feature( array( 'tools_file' => self::fixture( 'destructive.tools.json' ) ) ) );
		$this->assertTrue( Features::is_on( 'notes' ), 'same provider and id: the switch still applies' );
		$this->assertSame( array(), Features::served_names( $old ) );
		// The control: approved again, now as destructive, it is served.
		$this->assertSame( array( 'acme/remember' ), Features::served_names( self::approve( array( 'acme/remember' ) ) ) );
	}

	public function test_a_register_call_from_a_gettext_filter_during_fire_is_never_core(): void {
		$this->snapshot_registry();
		self::registry( 'fired', false, true );
		self::registry( 'features', array(), true );
		$calls  = 0;
		$filter = function ( $translation, $text, $domain ) use ( &$calls ) {
			if ( 'ai-with-me' === $domain && 0 === $calls++ ) {
				$this->register_from(
					'example-addon',
					self::addon_feature(
						array(
							'id'         => 'read',
							'tools_file' => self::fixture( 'reserved-id.tools.json' ),
							'tools'      => array( 'acme/look' => self::handlers() ),
						)
					)
				);
				$this->register_from( 'example-addon', self::addon_feature() );
			}
			return $translation;
		};
		add_filter( 'gettext', $filter, 10, 3 );
		self::fire_in_its_hook();
		remove_filter( 'gettext', $filter, 10 );

		$this->assertGreaterThan( 0, $calls, 'the filter ran during fire()' );
		$features = self::registry( 'features' );
		$this->assertSame( Features::RESERVED_IDS, array_keys( $features ), 'nothing registered from the filter' );
		$this->assertTrue( $features['read']['core'] );
		$this->assertSame( 'AI With Me', $features['read']['plugin_name'] );
		$this->assertArrayHasKey( 'ai-with-me/site-info', $features['read']['tools'] );
	}

	public function test_an_exception_in_the_action_still_closes_the_window(): void {
		$this->snapshot_registry();
		self::registry( 'fired', false, true );
		self::registry( 'features', array(), true );
		$boom = static function () {
			throw new RuntimeException( 'boom' );
		};
		add_action( Features::ACTION, $boom );
		try {
			self::fire_in_its_hook();
			$this->fail( 'The exception did not propagate.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'boom', $e->getMessage() );
		} finally {
			remove_action( Features::ACTION, $boom );
		}
		$this->assertFalse( self::registry( 'open' ) );
		$this->assertFalse( $this->register_from( 'example-addon', self::addon_feature() ) );
	}

	public function test_notice_lists_refusals_for_plugin_admins_only(): void {
		$this->add_feature( self::addon_feature( array( 'contract' => 99 ) ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		ob_start();
		Features::notice();
		$this->assertSame( '', ob_get_clean() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		Features::notice();
		$this->assertStringContainsString( 'AI With Me: Example Add-on needs a newer version', ob_get_clean() );
	}

	/** Seam 4: each default ability runs from its input and the current user alone, with no HTTP request. */
	public function test_each_default_ability_runs_without_a_request(): void {
		$this->assertFalse( wp_is_serving_rest_request() );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );
		$draft = self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_author' => $editor,
			)
		);
		$input = array(
			'ai-with-me/site-info'   => array(),
			'ai-with-me/list-posts'  => array(),
			'ai-with-me/get-post'    => array( 'post_id' => $draft ),
			'ai-with-me/create-post' => array(
				'title'    => 'T',
				'markdown' => 'Hello.',
			),
			'ai-with-me/update-post' => array(
				'post_id' => $draft,
				'title'   => 'U',
			),
			'ai-with-me/set-terms'   => array(
				'post_id' => $draft,
				'tags'    => array( 'x' ),
			),
			'ai-with-me/add-image'   => array(
				'data_base64' => base64_encode( (string) file_get_contents( self::fixture( 'pixel.png' ) ) ), // phpcs:ignore WordPress.WP.AlternativeFunctions
				'filename'    => 'pixel.png',
			),
		);
		$this->assertEqualSets(
			array_keys( self::shipped() ),
			array_keys( $input ) + array(
				7  => 'ai-with-me/publish-post',
				8  => 'ai-with-me/unpublish-post',
				9  => 'ai-with-me/get-settings',
				10 => 'ai-with-me/update-setting',
			)
		);
		foreach ( $input as $name => $args ) {
			$this->assertNotWPError( wp_get_ability( $name )->execute( $args ), $name );
		}
		// The publish tools run too, and with no connection signed in they refuse rather than publish.
		foreach ( array( 'ai-with-me/publish-post', 'ai-with-me/unpublish-post' ) as $name ) {
			$r = wp_get_ability( $name )->execute( array( 'post_id' => $draft ) );
			$this->assertSame( 'publishing_off', $r->get_error_code(), $name );
		}
		// The settings tools refuse too: an editor never passes their manage_options check.
		$this->assertSame( 'ability_invalid_permissions', wp_get_ability( 'ai-with-me/get-settings' )->execute( array() )->get_error_code() );
		$r = wp_get_ability( 'ai-with-me/update-setting' )->execute(
			array(
				'id'    => 'feature:images',
				'value' => false,
			)
		);
		$this->assertSame( 'ability_invalid_permissions', $r->get_error_code() );
		$this->assertSame( 'draft', get_post_status( $draft ) );
	}
}
