<?php
// Stand-ins for the BlocksyHomeTest. Every definition is guarded, so the other
// test files keep their own stubs.
if ( ! class_exists( 'WP_Post' ) ) {
	class WP_Post {
		public $ID;

		public function __construct( int $id = 0 ) {
			$this->ID = $id;
		}
	}
}
if ( ! function_exists( 'get_permalink' ) ) {
	function get_permalink( $post = 0 ) {
		$id = is_object( $post ) ? (int) $post->ID : (int) $post;
		return 'https://site.example/?p=' . $id;
	}
}
if ( ! function_exists( 'get_the_title' ) ) {
	function get_the_title( $post = 0 ) {
		$id = is_object( $post ) ? (int) $post->ID : (int) $post;
		return (string) ( $GLOBALS['fc_home_feed_titles'][ $id ] ?? $GLOBALS['fc_test_title'] ?? '' );
	}
}
if ( ! function_exists( 'get_the_excerpt' ) ) {
	function get_the_excerpt( $post = null ) {
		$id = is_object( $post ) ? (int) $post->ID : (int) $post;
		return (string) ( $GLOBALS['fc_home_feed_excerpts'][ $id ] ?? $GLOBALS['fc_test_excerpt'] ?? '' );
	}
}
if ( ! function_exists( 'wp_trim_words' ) ) {
	function wp_trim_words( $text, $num_words = 55, $more = null ) {
		return (string) $text;
	}
}
if ( ! function_exists( 'has_post_thumbnail' ) ) {
	function has_post_thumbnail( $post = null ) {
		return ! empty( $GLOBALS['fc_home_feed_thumb'] ) || ! empty( $GLOBALS['fc_test_thumbnail'] );
	}
}
if ( ! function_exists( 'get_the_post_thumbnail' ) ) {
	function get_the_post_thumbnail( $post = null, $size = 'post-thumbnail', $attr = array() ) {
		$style = isset( $attr['style'] ) ? ' style="' . $attr['style'] . '"' : '';
		return '<img src="https://example.test/bild.jpg" alt=""' . $style . '>';
	}
}
if ( ! function_exists( 'get_the_date' ) ) {
	function get_the_date( $format = '', $post = null ) {
		return 'c' === $format ? '2026-12-23T10:00:00+00:00' : '23.12.2026';
	}
}
if ( ! function_exists( 'wp_enqueue_style' ) ) {
	function wp_enqueue_style( $handle, $src = '', $deps = array(), $ver = false, $media = 'all' ) {
		$GLOBALS['fc_home_feed_styles'][] = $handle;
	}
}
if ( ! function_exists( 'sanitize_title' ) ) {
	function sanitize_title( $title, $fallback_title = '', $context = 'save' ) {
		$slug = trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( trim( (string) $title ) ) ), '-' );
		return '' === $slug ? (string) $fallback_title : $slug;
	}
}
if ( ! function_exists( 'get_posts' ) ) {
	function get_posts( $args = array() ) {
		if ( isset( $GLOBALS['fc_home_feed_posts'] ) ) {
			return $GLOBALS['fc_home_feed_posts'];
		}
		return $GLOBALS['fc_attachments'][ (int) ( $args['post_parent'] ?? 0 ) ] ?? array();
	}
}
if ( ! function_exists( 'get_theme_mod' ) ) {
	function get_theme_mod( $name, $default = false ) {
		return $GLOBALS['fc_theme_mods'][ $name ] ?? $default;
	}
}
if ( ! function_exists( 'is_front_page' ) ) {
	function is_front_page() {
		return (bool) ( $GLOBALS['fc_front_page'] ?? $GLOBALS['fc_dedupe_front_page'] ?? false );
	}
}
if ( ! function_exists( 'plugins_url' ) ) {
	function plugins_url( $path = '', $plugin = '' ) {
		return 'https://example.com/wp-content/plugins/cross-source-fact-check/' . ltrim( (string) $path, '/' );
	}
}
if ( ! function_exists( 'checked' ) ) {
	function checked( $checked, $current = true, $echo = true ) {
		$result = (string) $checked === (string) $current ? ' checked="checked"' : '';
		if ( $echo ) {
			echo $result;
		}
		return $result;
	}
}
if ( ! class_exists( 'WP_Customize_Control' ) ) {
	class WP_Customize_Control {
		public $manager;
		public $id;
		public $label       = '';
		public $description = '';
		public $choices     = array();
		public $section     = '';
		public $type        = '';
		public $settings    = array();
		public $priority    = 10;
		public $args        = array();

		private $test_value = '';

		public function __construct( $manager, $id, $args = array() ) {
			$this->manager = $manager;
			$this->id      = $id;
			$this->args    = $args;
			foreach ( array( 'label', 'description', 'choices', 'section', 'type', 'settings', 'priority' ) as $key ) {
				if ( array_key_exists( $key, $args ) ) {
					$this->$key = $args[ $key ];
				}
			}
			$this->test_value = $args['value'] ?? $args['default'] ?? '';
		}

		public function value( $setting_key = 'default' ) {
			return $this->test_value;
		}

		public function link( $setting_key = 'default' ) {
			echo 'data-setting="' . htmlspecialchars( (string) $this->id, ENT_QUOTES ) . '"';
		}
	}
}
if ( ! class_exists( 'WP_Customize_Manager' ) ) {
	class WP_Customize_Manager {
		public $panels   = array();
		public $sections = array();
		public $settings = array();
		public $controls = array();

		public function add_panel( $id, $args = array() ) {
			$this->panels[ $id ] = $args;
		}

		public function add_section( $id, $args = array() ) {
			$this->sections[ $id ] = $args;
		}

		public function add_setting( $id, $args = array() ) {
			$this->settings[ $id ] = $args;
		}

		public function add_control( $id, $args = array() ) {
			if ( $id instanceof WP_Customize_Control ) {
				$this->controls[ $id->id ] = $id;
				return $id;
			}
			$this->controls[ $id ] = $args;
			return $id;
		}
	}
}
