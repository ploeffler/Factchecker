<?php

namespace Factchecker\Tests;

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
		add_filter(
			'factchecker_public_roles',
			static function ( array $roles ): array {
				$roles['public_mandate']['reason'] = '   ';
				return $roles;
			}
		);
		$this->assertFalse( Images::public_person( 'public_mandate' ) );

		factchecker_test_reset();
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
