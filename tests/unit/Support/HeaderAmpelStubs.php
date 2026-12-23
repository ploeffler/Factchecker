<?php
// Stand-ins for HeaderAmpelTest. The test calls static methods of the 1.18
// summary widget, so the class only needs its WordPress base class to load.
if ( ! class_exists( 'WP_Widget' ) ) {
        class WP_Widget {
                public function __construct( $id_base = '', $name = '', $widget_options = array(), $control_options = array() ) {
                }
        }
}
