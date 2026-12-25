<?php

namespace Factchecker\Tests;

use Factchecker\Admin\SettingsPage;
use Factchecker\Check\Checker;
use Factchecker\Publish\Images;
use PHPUnit\Framework\TestCase;

/**
 * Person rule of release 1.18 (#372): a picture may show a person only with a
 * public role (office, spokesperson or mandate) from the editorial list, and
 * only after the management approved that entry. Everything else is not public.
 */
final class PublicPersonTest extends TestCase {

	protected function setUp(): void {
		factchecker_test_reset();
	}

	protected function tearDown(): void {
		factchecker_test_reset();
	}

	/**
	 * The switch sits in the Images tab, is off by default and the evidence is a
	 * normal setting of the same page, so the page keeps its capability.
	 */
	public function test_the_person_rule_is_a_switch_in_the_images_tab(): void {
		$switches = SettingsPage::switches();
		$this->assertArrayHasKey( Images::PERSON_RULE_OPTION, $switches, 'the person rule has its own switch' );
		$this->assertFalse( $switches[ Images::PERSON_RULE_OPTION ][0], 'the switch is off by default' );
		$this->assertArrayHasKey( Images::PERSON_RULE_OPTION, SettingsPage::info(), 'the switch has a help text' );
		$this->assertArrayHasKey( Images::PERSON_REVIEW_OPTION, SettingsPage::info(), 'the evidence has a help text' );

		$tab = new \ReflectionMethod( SettingsPage::class, 'tab_of' );
		$tab->setAccessible( true );
		$this->assertSame( 'images', $tab->invoke( null, Images::PERSON_RULE_OPTION ), 'the switch sits in the Images tab' );
		$this->assertSame( 'images', $tab->invoke( null, Images::PERSON_REVIEW_OPTION ), 'the evidence sits in the Images tab' );

		$registered = $this->registered_settings();
		$this->assertArrayHasKey( Images::PERSON_RULE_OPTION, $registered, 'the switch is a setting of the page' );
		$this->assertFalse( $registered[ Images::PERSON_RULE_OPTION ]['default'], 'the switch is registered off' );
		$this->assertArrayHasKey( Images::PERSON_REVIEW_OPTION, $registered, 'the evidence is a setting of the page' );
		$this->assertSame( '', $registered[ Images::PERSON_REVIEW_OPTION ]['default'], 'the evidence starts empty' );
		$this->assertSame( array( SettingsPage::class, 'sanitize_review' ), $registered[ Images::PERSON_REVIEW_OPTION ]['sanitize_callback'] );

		$src = $this->settings_source();
		$this->assertStringContainsString( "'manage_options', self::SLUG", $src, 'the page keeps the capability of the other settings' );
		$this->assertStringContainsString( 'switch_row( Images::PERSON_RULE_OPTION', $src, 'the switch is drawn on the images tab' );
		$this->assertStringContainsString( 'esc_attr( Images::PERSON_REVIEW_OPTION )', $src, 'the evidence field is drawn on the images tab' );
	}

	/**
	 * The form path of the settings page: nothing set keeps the rule off, the
	 * switch alone keeps it off, both together turn it on and a blank evidence
	 * turns it off again.
	 */
	public function test_the_settings_form_enables_the_rule_only_with_the_evidence(): void {
		$settings = $this->registered_settings();

		$this->assertFalse( Images::public_person_rule(), 'nothing set: the rule is off' );

		update_option( Images::PERSON_RULE_OPTION, $settings[ Images::PERSON_RULE_OPTION ]['sanitize_callback']( '1' ) );
		$this->assertTrue( (bool) get_option( Images::PERSON_RULE_OPTION, false ), 'the form saved the switch' );
		$this->assertFalse( Images::public_person_rule(), 'the switch alone enables nothing' );
		$this->assertFalse( Images::public_person( 'public_office' ) );

		update_option( Images::PERSON_REVIEW_OPTION, $settings[ Images::PERSON_REVIEW_OPTION ]['sanitize_callback']( '  Juristische Prüfung vom 22.12.2026, dokumentiert in #372.  ' ) );
		$this->assertTrue( Images::public_person_rule(), 'switch and evidence turn the rule on' );
		$this->assertTrue( Images::public_person( 'public_office' ), 'a public role now counts as public' );

		update_option( Images::PERSON_REVIEW_OPTION, $settings[ Images::PERSON_REVIEW_OPTION ]['sanitize_callback']( '   ' ) );
		$this->assertFalse( Images::public_person_rule(), 'a blank evidence keeps the rule off' );
		$this->assertFalse( Images::public_person( 'public_office' ) );

		update_option( Images::PERSON_REVIEW_OPTION, $settings[ Images::PERSON_REVIEW_OPTION ]['sanitize_callback']( 'Juristische Prüfung vom 22.12.2026, dokumentiert in #372.' ) );
		update_option( Images::PERSON_RULE_OPTION, $settings[ Images::PERSON_RULE_OPTION ]['sanitize_callback']( '0' ) );
		$this->assertFalse( (bool) get_option( Images::PERSON_RULE_OPTION, false ), 'the unchecked box saves off' );
		$this->assertFalse( Images::public_person_rule(), 'the evidence alone enables nothing' );
	}

	/**
	 * The evidence stays plain text: markup is removed, surrounding space is
	 * trimmed and anything that is not text stores nothing.
	 */
	public function test_the_evidence_is_stored_as_plain_text(): void {
		$this->registered_settings();
		$this->assertSame( 'Juristische Prüfung vom 22.12.2026', SettingsPage::sanitize_review( '  <b>Juristische Prüfung</b> vom 22.12.2026  ' ) );
		$this->assertSame( '', SettingsPage::sanitize_review( '   ' ) );
		$this->assertSame( '', SettingsPage::sanitize_review( array( 'kein Text' ) ) );
	}

	/**
	 * Registered settings of the page, with stubs for the WordPress API.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function registered_settings(): array {
		if ( ! function_exists( 'register_setting' ) ) {
			eval( 'function register_setting( $group, $option, $args = array() ) { $GLOBALS["fc_registered_settings"][ $option ] = $args; }' );
		}
		if ( ! function_exists( 'sanitize_text_field' ) ) {
			eval( 'function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }' );
		}
		$GLOBALS['fc_registered_settings'] = array();
		SettingsPage::settings();
		return (array) $GLOBALS['fc_registered_settings'];
	}

	/**
	 * Source of the settings page, for placement and capability checks.
	 */
	private function settings_source(): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/plugin/cross-source-fact-check/src/Admin/SettingsPage.php' );
	}

	/**
	 * Switches the rule on for the tests that exercise it; the shipped default is off.
	 */
	private static function enable_rule(): void {
		update_option( Images::PERSON_RULE_OPTION, true );
		update_option( Images::PERSON_REVIEW_OPTION, 'Juristische Prüfung vom 22.12.2026, dokumentiert in #372.' );
	}

	/**
	 * The default of 1.18 is off (Peter, 23.12.2026): without the switch every
	 * person topic keeps the strict handling of 1.17.1.
	 */
	public function test_the_person_rule_is_off_by_default(): void {
		$details = array( 'image_sensitivity' => 'public_office', 'image_kind' => 'institution', 'image_scene' => 'government building exterior', 'image_ok' => true );

		$this->assertFalse( Images::public_person_rule(), 'the rule is off without an explicit switch' );
		$this->assertFalse( Images::public_person( 'public_office' ), 'no public person while the rule is off' );
		$this->assertFalse( Images::person_image_allowed( $details, 'Regierungssprecher nennt neue Zahlen' ) );
		$this->assertTrue( Images::restricted( $details ), 'the strict handling of 1.17.1 stays' );
		$this->assertSame( array(), Images::commons_queries( array( 'image_sensitivity' => 'public_office', 'image_query' => array( 'Name' ) ), 'Regierungssprecher nennt neue Zahlen' ) );
		$this->assertFalse( Images::overridable( 'Regierungssprecher nennt neue Zahlen', 'government building exterior', 'public_office' ) );
		$this->assertSame( '', Images::neutral_scene( array( 'image_sensitivity' => 'public_office' ) )['scene'] );

		add_filter(
			'factchecker_public_person_rule',
			static function (): bool {
				return true;
			}
		);
		update_option( Images::PERSON_REVIEW_OPTION, 'Juristische Prüfung vom 22.12.2026, dokumentiert in #372.' );
		$this->assertTrue( Images::public_person_rule(), 'the switch can be turned on in code with the documented review' );
		$this->assertTrue( Images::public_person( 'public_office' ) );
	}

	/**
	 * Turning the rule on needs the documented legal review: the switch alone
	 * enables nothing, the review alone enables nothing, and the filter cannot
	 * bypass the review.
	 */
	public function test_the_rule_needs_a_documented_legal_review(): void {
		update_option( Images::PERSON_RULE_OPTION, true );
		$this->assertFalse( Images::public_person_rule(), 'the switch alone enables nothing' );

		factchecker_test_reset();
		update_option( Images::PERSON_REVIEW_OPTION, 'Juristische Prüfung vom 22.12.2026, dokumentiert in #372.' );
		$this->assertFalse( Images::public_person_rule(), 'the review alone enables nothing' );
		$this->assertFalse( Images::public_person( 'public_office' ) );

		factchecker_test_reset();
		add_filter(
			'factchecker_public_person_rule',
			static function (): bool {
				return true;
			}
		);
		$this->assertFalse( Images::public_person_rule(), 'the filter does not bypass the review' );

		factchecker_test_reset();
		update_option( Images::PERSON_RULE_OPTION, true );
		update_option( Images::PERSON_REVIEW_OPTION, '   ' );
		$this->assertFalse( Images::public_person_rule(), 'a blank review does not count' );

		factchecker_test_reset();
		update_option( Images::PERSON_RULE_OPTION, true );
		update_option( Images::PERSON_REVIEW_OPTION, array( 'not', 'a', 'reference' ) );
		$this->assertFalse( Images::public_person_rule(), 'a review that is not text does not count' );
	}

	/**
	 * Fixed cases of the rule: public role, private person, victim, minor and an
	 * unclear case. With the rule on, only the public role may carry a person image.
	 *
	 * @return array<string,array{0:string,1:string,2:bool,3:bool}>
	 */
	public static function provider_fixed_cases(): array {
		return array(
			'public role'    => array( 'public_office', 'Bundeskanzler stellt die Reform vor', true, true ),
			'private person' => array( 'people', 'Nachbar äußert sich zu den Vorwürfen', false, false ),
			'victim'         => array( 'public_office', 'Opfer nach Anschlag identifiziert', true, false ),
			'minor'          => array( 'public_mandate', '15-Jährige aus Neustrelitz vermisst', true, false ),
			'unclear'        => array( 'public', 'Ein Mann äußert sich zu den Vorwürfen', false, false ),
		);
	}

	/**
	 * @dataProvider provider_fixed_cases
	 *
	 * @param string $sensitivity  Verdict the check returns.
	 * @param string $title        Headline of the topic.
	 * @param bool   $public       Whether the person counts as public.
	 * @param bool   $person_image Whether a picture of the person is allowed.
	 */
	public function test_fixed_cases_with_the_rule_on( string $sensitivity, string $title, bool $public, bool $person_image ): void {
		self::enable_rule();
		$briefing = Checker::verify( self::answer( array( 'image_sensitivity' => $sensitivity, 'title' => $title ) ), array() );

		$this->assertSame( $public, Images::public_person( (string) $briefing['image_sensitivity'] ) );
		$this->assertSame( $person_image, Images::person_image_allowed( $briefing, $title ) );
	}

	/**
	 * @dataProvider provider_fixed_cases
	 *
	 * @param string $sensitivity Verdict the check returns.
	 * @param string $title       Headline of the topic.
	 */
	public function test_fixed_cases_with_the_rule_off_keep_the_strict_handling( string $sensitivity, string $title ): void {
		$briefing = Checker::verify( self::answer( array( 'image_sensitivity' => $sensitivity, 'title' => $title ) ), array() );

		$this->assertFalse( Images::public_person_rule() );
		$this->assertFalse( Images::public_person( (string) $briefing['image_sensitivity'] ) );
		$this->assertFalse( Images::person_image_allowed( $briefing, $title ) );
		$this->assertTrue( Images::restricted( $briefing ) );
		$this->assertSame( array(), Images::commons_queries( $briefing, $title ) );
	}

	/**
	 * A complete answer as the model returns it.
	 *
	 * @param array<string,mixed> $overrides Fields to change.
	 * @return array<string,mixed>
	 */
	private static function answer( array $overrides = array() ): array {
		return $overrides + array(
			'title'             => 'Regierungssprecher nennt neue Zahlen',
			'headline_long'     => 'Der Regierungssprecher nennt neue Zahlen.',
			'summary'           => 'Die Zahlen wurden am Montag vorgestellt.',
			'claims'            => array(),
			'place'             => 'Berlin',
			'image_kind'        => 'institution',
			'image_query'       => array( 'Bundespressestelle Berlin' ),
			'image_sensitivity' => 'public_spokesperson',
			'image_scene'       => 'government building exterior, empty forecourt',
			'image_ok'          => true,
			'image_reason'      => 'Öffentliche Person mit Sprecheramt',
		);
	}

	/**
	 * The editorial list has exactly the roles the check may name.
	 */
	public function test_definition_roles_are_public(): void {
		self::enable_rule();
		$this->assertSame( Checker::IMAGE_PUBLIC_ROLES, array_keys( Images::PUBLIC_ROLES ) );
		foreach ( Checker::IMAGE_PUBLIC_ROLES as $role ) {
			$briefing = Checker::verify( self::answer( array( 'image_sensitivity' => $role ) ), array() );
			$this->assertSame( $role, $briefing['image_sensitivity'], $role );
			$this->assertTrue( Images::public_person( $role ), $role );
			$this->assertTrue( Images::person_image_allowed( $briefing, (string) $briefing['title'] ), $role );
		}
	}

	/**
	 * Unclear cases are never public: an unknown answer counts as non-public,
	 * and answers from before the rule stay as they were.
	 */
	public function test_unclear_cases_are_not_public(): void {
		self::enable_rule();
		$unknown = Checker::verify( self::answer( array( 'image_sensitivity' => 'public' ) ), array() );
		$this->assertSame( 'people', $unknown['image_sensitivity'], 'a rule the check does not know counts as non-public' );
		$this->assertFalse( Images::public_person( (string) $unknown['image_sensitivity'] ) );

		$empty = Checker::verify( self::answer( array( 'image_sensitivity' => '' ) ), array() );
		$this->assertSame( 'people', $empty['image_sensitivity'] );

		$old = self::answer();
		unset( $old['image_sensitivity'] );
		$old = Checker::verify( $old, array() );
		$this->assertSame( 'none', $old['image_sensitivity'], 'an old answer stays without a person rule' );
		$this->assertFalse( Images::public_person( (string) $old['image_sensitivity'] ) );

		$this->assertFalse( Images::public_person( 'people' ) );
		$this->assertFalse( Images::public_person( '' ) );
		$this->assertFalse( Images::public_person( 'public' ) );
	}

	/**
	 * Victims, suspects, minors, missing persons and private persons never get
	 * a picture of the person, even when the check names a public role.
	 */
	public function test_protected_groups_never_get_a_person_image(): void {
		self::enable_rule();
		$details = array( 'image_sensitivity' => 'public_office', 'image_kind' => 'place', 'image_ok' => true );
		$titles  = array(
			'Opfer nach Anschlag identifiziert',
			'Verdächtiger festgenommen',
			'15-Jährige aus Neustrelitz vermisst',
			'Kinder nach Brand in Sicherheit',
		);
		foreach ( $titles as $title ) {
			$this->assertFalse( Images::person_image_allowed( $details, $title ), $title );
		}
		$this->assertFalse( Images::person_image_allowed( array( 'image_sensitivity' => 'people' ), 'Personalie im Kanzleramt sorgt für Debatten' ), 'a private person stays private' );
		$this->assertSame( array(), Images::commons_queries( array( 'image_sensitivity' => 'public_office', 'image_query' => array( 'Name' ) ), '15-Jährige aus Neustrelitz vermisst' ), 'no Commons search for a minor' );
	}

	/**
	 * A public person is no longer blocked as a whole: Commons and a neutral
	 * scene stay possible, while the AI still never shows a real person.
	 */
	public function test_public_person_is_no_longer_blocked_as_a_whole(): void {
		self::enable_rule();
		$briefing = Checker::verify( self::answer(), array() );
		$this->assertFalse( Images::restricted( $briefing ) );
		$this->assertSame( array( 'Bundespressestelle Berlin' ), Images::commons_queries( $briefing, (string) $briefing['title'] ) );
		$this->assertTrue( Images::person_image_allowed( $briefing, (string) $briefing['title'] ) );

		$this->assertFalse( Images::overridable( (string) $briefing['title'], 'a person at a lectern', 'public_spokesperson' ), 'the AI never shows a person' );
		$this->assertFalse( Images::topic_suitable( (string) $briefing['title'], 'minister at a lectern in front of a crowd', true, 'public_spokesperson', 'institution' ) );
	}

	/**
	 * The editorial list guards the rule: an entry without approval or without
	 * a reason does not make a person public.
	 */
	public function test_the_editorial_list_needs_approval_and_a_reason(): void {
		self::enable_rule();
		add_filter(
			'factchecker_public_roles',
			static function ( array $roles ): array {
				$roles['public_office']['approved'] = false;
				return $roles;
			}
		);
		$this->assertFalse( Images::public_person( 'public_office' ) );
		$this->assertTrue( Images::public_person( 'public_spokesperson' ), 'the other entries stay approved' );

		factchecker_test_reset();
		self::enable_rule();
		add_filter(
			'factchecker_public_roles',
			static function ( array $roles ): array {
				$roles['public_mandate']['reason'] = '   ';
				return $roles;
			}
		);
		$this->assertFalse( Images::public_person( 'public_mandate' ) );

		factchecker_test_reset();
		self::enable_rule();
		add_filter(
			'factchecker_public_roles',
			static function (): string {
				return 'not a list';
			}
		);
		$this->assertFalse( Images::public_person( 'public_office' ) );
	}

	/**
	 * The check asks for the three roles and treats every other case as non-public.
	 */
	public function test_the_check_asks_for_the_public_roles(): void {
		$system = Checker::system();
		foreach ( array( 'public_office', 'public_spokesperson', 'public_mandate', 'office', 'spokesperson', 'mandate', 'unclear case', 'never public' ) as $needle ) {
			$this->assertStringContainsString( $needle, $system, $needle );
		}
		$schema = Checker::schema();
		$this->assertSame( Checker::IMAGE_SENSITIVITIES, $schema['properties']['image_sensitivity']['enum'] );
		$this->assertContains( 'image_sensitivity', $schema['required'] );
	}
}
