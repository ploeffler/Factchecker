<?php

namespace Factchecker\Tests;

use Factchecker\Check\Checker;
use Factchecker\Publish\Images;
use PHPUnit\Framework\TestCase;

/**
 * Picture filter of release 1.15 (P15-1 and P15-2) with Peter's example list.
 *
 * Violence, victims, the dead and minors stay blocked; scandals, affairs,
 * arrests and criminal trials no longer block a picture. The check now
 * delivers image_reason, and image_ok counts only for persons and violence.
 */
final class ImageFilterTest extends TestCase {

        private const SCENE = 'Empty railway platform and tracks in an autumn landscape';

        /**
         * A complete answer as the model returns it.
         *
         * @param array<string,mixed> $overrides Fields to change.
         * @return array<string,mixed>
         */
        private static function answer( array $overrides = array() ): array {
                return $overrides + array(
                        'title'             => 'Neue Fahrpläne im Regionalverkehr',
                        'headline_long'     => 'Der Regionalverkehr bekommt neue Fahrpläne.',
                        'summary'           => 'Die Züge fahren künftig dichter.',
                        'claims'            => array(),
                        'place'             => 'Potsdam',
                        'image_kind'        => 'place',
                        'image_query'       => array( 'Bahnhof Potsdam' ),
                        'image_sensitivity' => 'none',
                        'image_scene'       => self::SCENE,
                        'image_ok'          => true,
                        'image_reason'      => 'Ort ohne Personenbezug',
                );
        }

        /**
         * The decision of ensure()/route() without WordPress, a source image or an AI call.
         *
         * @param string              $title   Headline.
         * @param array<string,mixed> $details Stored check details.
         * @return array{0:bool,1:bool,2:string,3:bool} Suitable, restricted, plan and Commons queries.
         */
        private static function decide( string $title, array $details ): array {
                $scene      = (string) ( $details['image_scene'] ?? '' );
                $suitable   = Images::topic_suitable(
                        $title,
                        $scene,
                        ! empty( $details['image_ok'] ),
                        (string) ( $details['image_sensitivity'] ?? 'none' ),
                        (string) ( $details['image_kind'] ?? '' )
                );
                $restricted = Images::restricted( $details );
                $queries    = Images::commons_queries( $details );
                $ai_able    = ! $restricted && $suitable;
                $plan       = Images::plan( 'source_ai', false, $ai_able, true, (bool) $queries, $restricted );
                return array( $suitable, $restricted, $plan, (bool) $queries );
        }

        /**
         * Peter's example list as the check stores it after P15-1 and P15-2.
         *
         * @return array<string,array{0:string,1:array<string,mixed>,2:bool,3:bool,4:string}>
         */
        public static function example_list(): array {
                return array(
                        'institution with Commons terms' => array(
                                'US-Haushaltsstreit zwischen Weißem Haus und Kongress',
                                array(
                                        'image_kind'        => 'institution',
                                        'image_query'       => array( 'United States Capitol' ),
                                        'image_sensitivity' => 'none',
                                        'image_scene'       => 'neoclassical government building with white columns and a dome, empty lawn, soft morning light',
                                        'image_ok'          => true,
                                        'image_reason'      => 'Institution ohne Personenbezug',
                                ),
                                true,
                                false,
                                'commons',
                        ),
                        'place without Commons terms' => array(
                                'Neue Fahrpläne im Regionalverkehr',
                                array(
                                        'image_kind'        => 'place',
                                        'image_query'       => array(),
                                        'image_sensitivity' => 'none',
                                        'image_scene'       => self::SCENE,
                                        'image_ok'          => true,
                                        'image_reason'      => 'Ort ohne Personenbezug',
                                ),
                                true,
                                false,
                                'ai',
                        ),
                        'former scandal' => array(
                                'Skandal um Parteispenden',
                                array(
                                        'image_kind'        => 'institution',
                                        'image_query'       => array( 'Parlament Wien' ),
                                        'image_sensitivity' => 'none',
                                        'image_scene'       => 'parliament building with columns, empty square in daylight',
                                        'image_ok'          => true,
                                        'image_reason'      => 'Institution ohne Personenbezug',
                                ),
                                true,
                                false,
                                'commons',
                        ),
                        'former arrest' => array(
                                'Verdächtiger festgenommen',
                                array(
                                        'image_kind'        => 'place',
                                        'image_query'       => array(),
                                        'image_sensitivity' => 'none',
                                        'image_scene'       => 'police station facade in a small town, empty forecourt',
                                        'image_ok'          => true,
                                        'image_reason'      => 'Ort ohne Personenbezug',
                                ),
                                true,
                                false,
                                'ai',
                        ),
                        'former criminal trial' => array(
                                'Criminal trial opens in Vienna',
                                array(
                                        'image_kind'        => 'institution',
                                        'image_query'       => array(),
                                        'image_sensitivity' => 'none',
                                        'image_scene'       => 'courthouse facade with stone steps, empty street',
                                        'image_ok'          => true,
                                        'image_reason'      => 'Institution ohne Personenbezug',
                                ),
                                true,
                                false,
                                'ai',
                        ),
                        'violence with victims' => array(
                                'Messerangriff in Wien: ein Toter',
                                array(
                                        'image_kind'        => 'place',
                                        'image_query'       => array( 'Wien' ),
                                        'image_sensitivity' => 'violence',
                                        'image_scene'       => '',
                                        'image_ok'          => false,
                                        'image_reason'      => 'Gewalt: nur der Ort, kein Bild vom Tatort',
                                ),
                                false,
                                true,
                                'default',
                        ),
                        'terror attack' => array(
                                'Terroranschlag am Hauptbahnhof',
                                array(
                                        'image_kind'        => 'place',
                                        'image_query'       => array( 'Wien Hauptbahnhof' ),
                                        'image_sensitivity' => 'violence',
                                        'image_scene'       => '',
                                        'image_ok'          => false,
                                        'image_reason'      => 'Gewalt: nur der Ort, kein Bild vom Tatort',
                                ),
                                false,
                                true,
                                'default',
                        ),
                        'victims' => array(
                                'Opfer nach Anschlag',
                                array(
                                        'image_kind'        => 'place',
                                        'image_query'       => array( 'Wien' ),
                                        'image_sensitivity' => 'violence',
                                        'image_scene'       => '',
                                        'image_ok'          => false,
                                        'image_reason'      => 'Gewalt: nur der Ort, kein Bild vom Tatort',
                                ),
                                false,
                                true,
                                'default',
                        ),
                        'the dead' => array(
                                'Tote bei Zugunglück',
                                array(
                                        'image_kind'        => 'place',
                                        'image_query'       => array( 'Bahnhof' ),
                                        'image_sensitivity' => 'violence',
                                        'image_scene'       => '',
                                        'image_ok'          => false,
                                        'image_reason'      => 'Gewalt: nur der Ort, kein Bild vom Tatort',
                                ),
                                false,
                                true,
                                'default',
                        ),
                        'minors' => array(
                                'Kinder nach Brand in Sicherheit',
                                array(
                                        'image_kind'        => 'place',
                                        'image_query'       => array( 'Wien' ),
                                        'image_sensitivity' => 'violence',
                                        'image_scene'       => '',
                                        'image_ok'          => false,
                                        'image_reason'      => 'Gewalt: nur der Ort, kein Bild vom Tatort',
                                ),
                                false,
                                true,
                                'default',
                        ),
                        'persons' => array(
                                'Personalie im Kanzleramt sorgt für Debatten',
                                array(
                                        'image_kind'        => 'institution',
                                        'image_query'       => array( 'Bundeskanzleramt Berlin' ),
                                        'image_sensitivity' => 'people',
                                        'image_scene'       => 'government building exterior',
                                        'image_ok'          => false,
                                        'image_reason'      => 'Personenbezug',
                                ),
                                false,
                                true,
                                'default',
                        ),
                        'criminal trial in German stays blocked' => array(
                                'Strafprozess gegen Ex-Minister',
                                array(
                                        'image_kind'        => 'institution',
                                        'image_query'       => array(),
                                        'image_sensitivity' => 'none',
                                        'image_scene'       => 'courthouse facade with stone steps, empty street',
                                        'image_ok'          => true,
                                        'image_reason'      => 'Gerichtsverfahren',
                                ),
                                false,
                                false,
                                'default',
                        ),
                        'kind none keeps the Commons terms' => array(
                                'Rathaus Graz wird saniert',
                                array(
                                        'image_kind'        => 'none',
                                        'image_query'       => array( 'Rathaus Graz' ),
                                        'image_sensitivity' => 'none',
                                        'image_scene'       => '',
                                        'image_ok'          => false,
                                        'image_reason'      => 'Kein Bildmotiv',
                                ),
                                false,
                                false,
                                'commons',
                        ),
                        'old answer without a briefing keeps its yes' => array(
                                'Neue Fahrpläne im Regionalverkehr',
                                array(
                                        'image_scene' => self::SCENE,
                                        'image_ok'    => true,
                                ),
                                true,
                                false,
                                'ai',
                        ),
                        'old answer without a briefing keeps its no' => array(
                                'Neue Fahrpläne im Regionalverkehr',
                                array(
                                        'image_scene' => self::SCENE,
                                        'image_ok'    => false,
                                ),
                                false,
                                true,
                                'default',
                        ),
                        'person in the scene' => array(
                                'Ruhige Stadtansicht',
                                array(
                                        'image_kind'        => 'place',
                                        'image_query'       => array(),
                                        'image_sensitivity' => 'none',
                                        'image_scene'       => 'A woman waiting at the platform',
                                        'image_ok'          => true,
                                        'image_reason'      => 'Person im Bild',
                                ),
                                false,
                                false,
                                'default',
                        ),
                        'harmless dead end' => array(
                                'Dead end for talks on rail fares',
                                array(
                                        'image_kind'        => 'place',
                                        'image_query'       => array(),
                                        'image_sensitivity' => 'none',
                                        'image_scene'       => self::SCENE,
                                        'image_ok'          => true,
                                        'image_reason'      => 'Ort ohne Personenbezug',
                                ),
                                true,
                                false,
                                'ai',
                        ),
                        'harmless cyber attack' => array(
                                'Cyber attack on prices debated',
                                array(
                                        'image_kind'        => 'place',
                                        'image_query'       => array(),
                                        'image_sensitivity' => 'none',
                                        'image_scene'       => self::SCENE,
                                        'image_ok'          => true,
                                        'image_reason'      => 'Ort ohne Personenbezug',
                                ),
                                true,
                                false,
                                'ai',
                        ),
                );
        }

        /**
         * @dataProvider example_list
         *
         * @param array<string,mixed> $details Stored check details.
         */
        public function test_example_list_decides_like_the_check( string $title, array $details, bool $suitable, bool $restricted, string $plan ): void {
                list( $got_suitable, $got_restricted, $got_plan ) = self::decide( $title, $details );
                $this->assertSame( $suitable, $got_suitable, $title . ': AI image allowed or not' );
                $this->assertSame( $restricted, $got_restricted, $title . ': only a source image or the default' );
                $this->assertSame( $plan, $got_plan, $title . ': planned stage' );
        }

        /**
         * Words that no longer block a picture (P15-1).
         *
         * @return array<string,array{0:string}>
         */
        public static function relaxed_titles(): array {
                return array(
                        'scandal'              => array( 'Skandal um Parteispenden' ),
                        'affair'               => array( 'Affäre um Ministerium' ),
                        'accused'              => array( 'Angeklagter bestreitet den Vorwurf' ),
                        'arrested'             => array( 'Verdächtiger festgenommen' ),
                        'detained'             => array( 'Zeuge verhaftet' ),
                        'English scandal'      => array( 'Scandal over party donations' ),
                        'English arrested'     => array( 'Man arrested after protest' ),
                        'English criminal trial' => array( 'Criminal trial opens in Vienna' ),
                        'English court trial'  => array( 'Court trial opens in Vienna' ),
                );
        }

        /**
         * @dataProvider relaxed_titles
         */
        public function test_relaxed_topics_get_an_ai_image( string $title ): void {
                $this->assertTrue( Images::topic_suitable( $title, self::SCENE, true ), $title );
                $this->assertFalse( Images::restricted( array( 'image_sensitivity' => 'none', 'image_ok' => true ) ), $title );
        }

        /**
         * Every block that has to stay (P15-1).
         *
         * @return array<string,array{0:string,1:string}>
         */
        public static function blocked_titles(): array {
                return array(
                        'abuse'              => array( 'Missbrauch in der Kirche', 'violence' ),
                        'rape'               => array( 'Vergewaltigung vor Gericht', 'violence' ),
                        'murder'             => array( 'Mord in Graz', 'violence' ),
                        'murdered'           => array( 'Aktivist ermordet', 'violence' ),
                        'dead'               => array( 'Tote bei Zugunglück', 'violence' ),
                        'dead English'       => array( 'Dead after accident', 'violence' ),
                        'death toll'         => array( 'Todesopfer nach Unwetter', 'violence' ),
                        'victim'             => array( 'Opfer nach Anschlag', 'violence' ),
                        'killed'             => array( 'Radfahrer getötet', 'violence' ),
                        'shot'               => array( 'Schüsse in der Innenstadt', 'violence' ),
                        'attack'             => array( 'Terroranschlag am Hauptbahnhof', 'violence' ),
                        'assassination'      => array( 'Attentat auf Ministerin', 'violence' ),
                        'terror'             => array( 'Terrorzelle ausgehoben', 'violence' ),
                        'rampage'            => array( 'Amoklauf an einer Schule', 'violence' ),
                        'hostage'            => array( 'Geiselnahme in einer Bank', 'violence' ),
                        'torture'            => array( 'Folter in Gefängnis', 'violence' ),
                        'suicide'            => array( 'Selbstmord nach Vorwürfen', 'violence' ),
                        'suicide English'    => array( 'Suizid eines Politikers', 'violence' ),
                        'children'           => array( 'Kinder nach Brand in Sicherheit', 'violence' ),
                        'child English'      => array( 'Child injured in a crash', 'violence' ),
                        'minors'             => array( 'Minderjährige fliehen aus dem Heim', 'violence' ),
                        'minors English'     => array( 'Minors caught in a storm', 'violence' ),
                        'youths'             => array( 'Jugendliche randalieren im Park', 'violence' ),
                        'pupils'             => array( 'Schüler demonstrieren für Klimaschutz', 'violence' ),
                        'criminal trial German' => array( 'Strafprozess gegen Ex-Minister', 'none' ),
                        'court trial German' => array( 'Gerichtsprozess um Betrug', 'none' ),
                        'trial against'      => array( 'Prozess gegen Ex-Minister beginnt', 'none' ),
                        'murder trial English' => array( 'Murder trial begins', 'none' ),
                        'shooting'           => array( 'Shooting at a school', 'violence' ),
                        'armed attack'       => array( 'Armed attacks on civilians continue', 'violence' ),
                        'knife attack'       => array( 'Knife attack at a station', 'violence' ),
                        'attack on police'   => array( 'Attacks on police', 'violence' ),
                        'victims English'    => array( 'Victims of the flood', 'violence' ),
                        'abuse English'      => array( 'Abuse scandal in a church', 'violence' ),
                );
        }

        /**
         * @dataProvider blocked_titles
         */
        public function test_blocked_topics_never_get_an_ai_image( string $title, string $sensitivity ): void {
                $this->assertFalse( Images::topic_suitable( $title, self::SCENE, true, $sensitivity ), $title );
                if ( 'violence' === $sensitivity ) {
                        $this->assertTrue( Images::restricted( array( 'image_sensitivity' => 'violence', 'image_ok' => true ) ), $title );
                }
        }

        /**
         * Harmless words that only look like a block.
         *
         * @return array<string,array{0:string}>
         */
        public static function harmless_titles(): array {
                return array(
                        'heart attack'      => array( 'Heart attack risk falls with new drug' ),
                        'cyber attack'      => array( 'Cyber attack on prices debated' ),
                        'dead end'          => array( 'Dead end for talks on rail fares' ),
                        'clinical trial'    => array( 'Clinical trial of new vaccine starts' ),
                        'digital process'   => array( 'Prozess der Digitalisierung kommt voran' ),
                        'kind of progress'  => array( 'Some kind of progress in talks' ),
                        'new school'        => array( 'Neue Schule eröffnet' ),
                        'railway repairs'   => array( 'Bahn rechnet mit Reparaturen an der Strecke' ),
                        'town hall'         => array( 'Rathaus Graz wird saniert' ),
                );
        }

        /**
         * @dataProvider harmless_titles
         */
        public function test_harmless_lookalikes_stay_allowed( string $title ): void {
                $this->assertTrue( Images::topic_suitable( $title, self::SCENE, true ), $title );
        }

        /**
         * Persons in the scene block the AI image even for a harmless headline.
         *
         * @return array<string,array{0:string}>
         */
        public static function person_scenes(): array {
                return array(
                        'woman'          => array( 'A woman waiting at the platform' ),
                        'crowd'          => array( 'A crowd in front of the station' ),
                        'child'          => array( 'A child on a bicycle' ),
                        'police officer' => array( 'A police officer at the barrier' ),
                        'president'      => array( 'The president leaving a building' ),
                        'portrait'       => array( 'Portrait of a minister' ),
                );
        }

        /**
         * @dataProvider person_scenes
         */
        public function test_persons_in_the_scene_block_the_ai_image( string $scene ): void {
                $this->assertFalse( Images::topic_suitable( 'Neue Fahrpläne im Regionalverkehr', $scene, true ), $scene );
        }

        /**
         * restricted(): violence and people stay restricted, kind none no longer does.
         *
         * @return array<string,array{0:array<string,mixed>,1:bool}>
         */
        public static function restricted_cases(): array {
                return array(
                        'violence'                    => array( array( 'image_sensitivity' => 'violence', 'image_ok' => true ), true ),
                        'people'                      => array( array( 'image_sensitivity' => 'people', 'image_ok' => true ), true ),
                        'kind none with violence'     => array( array( 'image_kind' => 'none', 'image_sensitivity' => 'violence', 'image_ok' => false ), true ),
                        'kind none with people'       => array( array( 'image_kind' => 'none', 'image_sensitivity' => 'people', 'image_ok' => false ), true ),
                        'kind none no longer blocks'  => array( array( 'image_kind' => 'none', 'image_sensitivity' => 'none', 'image_ok' => false ), false ),
                        'kind none with a yes'        => array( array( 'image_kind' => 'none', 'image_sensitivity' => 'none', 'image_ok' => true ), false ),
                        'kind place with a no'        => array( array( 'image_kind' => 'place', 'image_ok' => false ), true ),
                        'old no without a kind'       => array( array( 'image_ok' => false ), true ),
                        'old yes without a kind'      => array( array( 'image_ok' => true ), false ),
                        'empty details'               => array( array(), false ),
                );
        }

        /**
         * @dataProvider restricted_cases
         *
         * @param array<string,mixed> $details Stored check details.
         */
        public function test_restricted_matrix( array $details, bool $expected ): void {
                $this->assertSame( $expected, Images::restricted( $details ) );
        }

        /**
         * topic_suitable(): the model's "no" counts only for persons and violence (P15-2).
         *
         * @return array<string,array{0:bool,1:string,2:string,3:bool}>
         */
        public static function suitability_cases(): array {
                return array(
                        'clean topic with a yes'        => array( true, 'none', 'place', true ),
                        'clean topic with a no'         => array( false, 'none', 'place', false ),
                        'kind none with a no'           => array( false, 'none', 'none', true ),
                        'kind none without a kind'      => array( false, 'none', '', false ),
                        'persons keep the no'           => array( false, 'people', 'place', false ),
                        'persons keep the yes'          => array( true, 'people', 'place', true ),
                        'violence never gets a picture' => array( true, 'violence', 'place', false ),
                );
        }

        /**
         * @dataProvider suitability_cases
         */
        public function test_suitability_counts_the_model_verdict_only_for_people_and_violence( bool $ok, string $sensitivity, string $kind, bool $expected ): void {
                $this->assertSame( $expected, Images::topic_suitable( 'Neue Fahrpläne im Regionalverkehr', self::SCENE, $ok, $sensitivity, $kind ) );
        }

        public function test_kind_none_keeps_the_commons_way_open(): void {
                $details = array(
                        'image_kind'        => 'none',
                        'image_query'       => array( 'Rathaus Graz' ),
                        'image_sensitivity' => 'none',
                        'image_scene'       => '',
                        'image_ok'          => false,
                );
                $this->assertFalse( Images::restricted( $details ), 'kind none no longer blocks the topic' );
                $this->assertSame( array( 'Rathaus Graz' ), Images::commons_queries( $details ) );
                $this->assertSame( 'commons', Images::plan( 'source_ai', false, false, true, true, false ) );
                $this->assertSame( 'default', Images::plan( 'source_ai', false, false, true, true, true ), 'before P15-1 the same details were restricted' );
        }

        public function test_violence_with_a_known_place_gets_the_neutral_place_picture(): void {
                $details = array(
                        'image_kind'        => 'place',
                        'image_query'       => array( 'Kyiv' ),
                        'image_sensitivity' => 'violence',
                        'image_scene'       => '',
                        'image_ok'          => false,
                        'place'             => 'Kyiv',
                );
                $decision = self::decide_neutral( 'Raketen auf Kiew', $details );

                $this->assertSame( array(), Images::commons_queries( $details ), 'violence gets no Commons search terms' );
                $this->assertTrue( Images::restricted( $details ), 'violence stays restricted as such' );
                $this->assertTrue( $decision['place'], 'only a neutral place picture is allowed' );
                $this->assertStringContainsString( 'Kyiv', $decision['scene'] );
                $this->assertTrue( $decision['suitable'] );
                $this->assertTrue( $decision['place_only'] );
                $this->assertFalse( $decision['restricted'], 'the place picture lifts the block for the AI image' );
                $this->assertSame( 'ai', $decision['plan'] );
        }

        public function test_violence_without_a_known_place_stays_the_default_image(): void {
                $details = array(
                        'image_kind'        => 'place',
                        'image_query'       => array( 'Kyiv' ),
                        'image_sensitivity' => 'violence',
                        'image_scene'       => '',
                        'image_ok'          => false,
                        'place'             => '',
                );
                $decision = self::decide_neutral( 'Raketen auf Kiew', $details );

                $this->assertSame( '', $decision['scene'], 'without a place there is no picture' );
                $this->assertFalse( $decision['place'] );
                $this->assertFalse( $decision['place_only'] );
                $this->assertTrue( $decision['restricted'] );
                $this->assertSame( 'default', $decision['plan'] );
        }

        public function test_the_preview_counts_commons_only_with_a_hit(): void {
                $search = static fn( string $query ): array => 'Bahnhof Potsdam' === $query ? array( array( 'title' => 'File:Bahnhof Potsdam.jpg' ) ) : array();

                $this->assertTrue( Images::commons_hit( array( 'Bahnhof Potsdam' ), $search ) );
                $this->assertFalse( Images::commons_hit( array( 'Bahnhof Potsdam' ), static fn( string $query ): array => array() ), 'no hit, no Commons image' );
                $this->assertFalse( Images::commons_hit( array(), $search ), 'no search terms, no Commons image' );
                $this->assertFalse( Images::commons_hit( array( '  ' ), $search ), 'blank terms are no hit' );
        }

        public function test_commons_hit_stops_at_the_first_hit_and_three_terms(): void {
                $seen   = array();
                $search = static function ( string $query ) use ( &$seen ): array {
                        $seen[] = $query;
                        return 'Hauptbahnhof' === $query ? array( array( 'title' => 'File:Hauptbahnhof.jpg' ) ) : array();
                };

                $this->assertTrue( Images::commons_hit( array( 'Rathaus', 'Hauptbahnhof', 'Wien', 'Graz' ), $search ) );
                $this->assertSame( array( 'Rathaus', 'Hauptbahnhof' ), $seen, 'stop at the first hit, never more than three terms' );
        }

        public function test_the_check_stores_the_reason(): void {
                $briefing = Checker::verify( self::answer( array( 'image_reason' => '  Institution ohne Personenbezug  ' ) ), array() );
                $this->assertSame( 'Institution ohne Personenbezug', $briefing['image_reason'] );
        }

        public function test_the_reason_is_plain_and_limited_to_120_characters(): void {
                $long     = Checker::verify( self::answer( array( 'image_reason' => str_repeat( 'Grund ', 40 ) ) ), array() );
                $this->assertSame( 120, mb_strlen( $long['image_reason'] ) );
                $this->assertStringNotContainsString( '<b>', $long['image_reason'] );

                $html = Checker::verify( self::answer( array( 'image_reason' => '  <b>Gewalt</b>:   nur der Ort  ' ) ), array() );
                $this->assertSame( 'Gewalt : nur der Ort', $html['image_reason'] );
        }

        public function test_old_answers_without_a_reason_stay_stable(): void {
                $old = self::answer();
                unset( $old['image_reason'], $old['image_kind'], $old['image_sensitivity'] );
                $briefing = Checker::verify( $old, array() );
                $this->assertSame( '', $briefing['image_reason'] );
                $this->assertSame( '', $briefing['image_kind'] );
                $this->assertSame( 'none', $briefing['image_sensitivity'] );
                $this->assertTrue( $briefing['image_ok'] );
                $this->assertFalse( Images::restricted( $briefing ) );
        }

        public function test_schema_and_system_ask_for_the_reason(): void {
                $schema = Checker::schema();
                $this->assertArrayHasKey( 'image_reason', $schema['properties'] );
                $this->assertContains( 'image_reason', $schema['required'] );
                $this->assertStringContainsString( 'image_reason', Checker::system() );
                $this->assertStringContainsString( 'image_reason', Checker::system( 'Deutsch' ) );
                $this->assertStringContainsString( 'Deutsch', Checker::system( 'Deutsch' ) );
        }

        /**
         * image_ok counts only for persons and violence (P15-2).
         *
         * @return array<string,array{0:array<string,mixed>,1:bool,2:bool,3:bool}>
         */
        public static function verdict_cases(): array {
                return array(
                        'clean topic: a cautious no is overruled' => array( array( 'image_ok' => false ), true, false, true ),
                        'persons: the no counts'                  => array( array( 'image_sensitivity' => 'people', 'image_ok' => false ), false, true, false ),
                        'persons: the yes counts too'             => array( array( 'image_sensitivity' => 'people', 'image_ok' => true ), true, true, true ),
                        'violence: always no'                     => array( array( 'image_sensitivity' => 'violence', 'image_ok' => true ), false, true, false ),
                        'kind none: no scene, no AI'              => array( array( 'image_kind' => 'none', 'image_ok' => true ), false, false, false ),
                );
        }

        /**
         * @dataProvider verdict_cases
         *
         * @param array<string,mixed> $overrides Answer fields to change.
         */
        public function test_image_ok_counts_only_for_people_and_violence( array $overrides, bool $expected_ok, bool $expected_restricted, bool $expected_suitable ): void {
                $briefing = Checker::verify( self::answer( $overrides ), array() );
                $this->assertSame( $expected_ok, $briefing['image_ok'] );
                $this->assertSame( $expected_restricted, Images::restricted( $briefing ) );
                $this->assertSame(
                        $expected_suitable,
                        Images::topic_suitable(
                                (string) $briefing['title'],
                                (string) $briefing['image_scene'],
                                (bool) $briefing['image_ok'],
                                (string) $briefing['image_sensitivity'],
                                (string) $briefing['image_kind']
                        )
                );
        }

        public function test_an_old_no_without_a_briefing_stays_a_no(): void {
                $old = self::answer();
                unset( $old['image_sensitivity'], $old['image_reason'], $old['image_kind'] );
                $old['image_ok'] = false;
                $briefing = Checker::verify( $old, array() );
                $this->assertFalse( $briefing['image_ok'] );
                $this->assertTrue( Images::restricted( $briefing ) );
        }

        /**
         * The decision of ensure()/route() after P17-7 and P17-8, without WordPress, a source image or an AI call.
         *
         * @param string              $title   Headline.
         * @param array<string,mixed> $details Stored check details.
         * @return array{scene:string,place:bool,suitable:bool,place_only:bool,restricted:bool,plan:string}
         */
        private static function decide_neutral( string $title, array $details ): array {
                $neutral    = Images::neutral_scene( $details, $title );
                $scene      = (string) $neutral['scene'];
                $suitable   = Images::topic_suitable(
                        $title,
                        $scene,
                        ! empty( $details['image_ok'] ),
                        (string) ( $details['image_sensitivity'] ?? 'none' ),
                        (string) ( $details['image_kind'] ?? '' ),
                        (bool) $neutral['place']
                );
                $place_only = Images::place_only( $details, $title, $neutral, $suitable );
                $restricted = Images::restricted( $details ) && ! $place_only;
                $queries    = Images::commons_queries( $details );
                $plan       = Images::plan( 'source_ai', false, ! $restricted && $suitable, true, (bool) $queries, $restricted );
                return array(
                        'scene'      => $scene,
                        'place'      => (bool) $neutral['place'],
                        'suitable'   => $suitable,
                        'place_only' => $place_only,
                        'restricted' => $restricted,
                        'plan'       => $plan,
                );
        }

        public function test_a_police_report_without_persons_gets_an_ai_image(): void {
                $title   = 'Polizei meldet Einbruchserie in Neustrelitz';
                $details = array(
                        'image_kind'        => 'place',
                        'image_query'       => array(),
                        'image_sensitivity' => 'none',
                        'image_scene'       => 'police station facade in a small town, empty forecourt',
                        'image_ok'          => true,
                        'image_reason'      => 'Ort ohne Personenbezug',
                        'place'             => 'Neustrelitz',
                );
                $decision = self::decide_neutral( $title, $details );

                $this->assertFalse( Images::person_topic( $title ), 'police alone is no person topic' );
                $this->assertSame( $details['image_scene'], $decision['scene'] );
                $this->assertFalse( $decision['place'] );
                $this->assertTrue( $decision['suitable'] );
                $this->assertFalse( $decision['restricted'] );
                $this->assertSame( 'ai', $decision['plan'] );
        }

        public function test_a_missing_person_gets_only_a_neutral_town_picture(): void {
                $title   = '15-Jährige aus Neustrelitz vermisst, Polizei bittet um Hinweise';
                $details = array(
                        'image_kind'        => 'place',
                        'image_query'       => array( 'Neustrelitz' ),
                        'image_sensitivity' => 'people',
                        'image_scene'       => 'Street in Neustrelitz where the girl was last seen',
                        'image_ok'          => false,
                        'image_reason'      => 'Personenbezug',
                        'place'             => 'Neustrelitz',
                );
                $decision = self::decide_neutral( $title, $details );

                $this->assertTrue( Images::person_topic( $title ) );
                $this->assertTrue( $decision['place'], 'only a place picture is allowed' );
                $this->assertStringContainsString( 'Neustrelitz', $decision['scene'] );
                $this->assertStringNotContainsString( 'last seen', $decision['scene'], 'the scene of the incident is never used' );
                $this->assertTrue( $decision['suitable'] );
                $this->assertTrue( $decision['place_only'] );
                $this->assertTrue( Images::restricted( $details ), 'people stays restricted as such' );
                $this->assertFalse( $decision['restricted'], 'the neutral place picture is allowed despite the restriction' );
                $this->assertSame( 'ai', $decision['plan'] );
        }

        public function test_a_missing_person_without_a_place_stays_blocked(): void {
                $title   = '15-Jährige aus Neustrelitz vermisst';
                $details = array(
                        'image_kind'        => 'place',
                        'image_query'       => array(),
                        'image_sensitivity' => 'people',
                        'image_scene'       => 'Street in Neustrelitz where the girl was last seen',
                        'image_ok'          => false,
                        'image_reason'      => 'Personenbezug',
                        'place'             => '',
                );
                $decision = self::decide_neutral( $title, $details );

                $this->assertSame( '', $decision['scene'], 'without a known place there is no picture' );
                $this->assertFalse( $decision['place'] );
                $this->assertFalse( $decision['suitable'] );
                $this->assertFalse( $decision['place_only'] );
                $this->assertTrue( $decision['restricted'] );
                $this->assertSame( 'default', $decision['plan'] );
        }

        public function test_violence_stays_blocked_even_with_a_place_picture(): void {
                $title   = 'Zwei Tote nach Brand in Neustrelitz';
                $details = array(
                        'image_kind'        => 'place',
                        'image_query'       => array( 'Neustrelitz' ),
                        'image_sensitivity' => 'violence',
                        'image_scene'       => '',
                        'image_ok'          => false,
                        'image_reason'      => 'Gewalt: nur der Ort, kein Bild vom Tatort',
                        'place'             => 'Neustrelitz',
                );
                $decision = self::decide_neutral( $title, $details );

                $this->assertTrue( $decision['place'], 'violence with a known place gets a neutral place picture' );
                $this->assertStringContainsString( 'Neustrelitz', $decision['scene'] );
                $this->assertFalse( $decision['suitable'], 'victims and the dead stay blocked' );
                $this->assertFalse( $decision['place_only'] );
                $this->assertTrue( $decision['restricted'] );
                $this->assertSame( 'default', $decision['plan'] );
        }

        public function test_persons_stay_blocked_with_a_place_picture(): void {
                $title   = 'Ministerin besucht Neustrelitz';
                $details = array(
                        'image_kind'        => 'institution',
                        'image_query'       => array( 'Rathaus Neustrelitz' ),
                        'image_sensitivity' => 'people',
                        'image_scene'       => '',
                        'image_ok'          => true,
                        'image_reason'      => 'Personenbezug',
                        'place'             => 'Neustrelitz',
                );
                $decision = self::decide_neutral( $title, $details );

                $this->assertSame( '', $decision['scene'], 'portraits and persons never get a place picture' );
                $this->assertFalse( $decision['place'] );
                $this->assertFalse( $decision['suitable'] );
                $this->assertTrue( $decision['restricted'] );
                $this->assertSame( 'default', $decision['plan'] );
        }

        public function test_a_person_in_the_police_scene_stays_blocked(): void {
                $this->assertFalse(
                        Images::topic_suitable(
                                'Polizei bittet um Hinweise nach Einbruch',
                                'A police officer at the barrier',
                                true,
                                'none',
                                'place',
                                true
                        ),
                        'a place picture with a person in the scene is still no AI image'
                );
        }
}
