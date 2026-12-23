<?php
// Stand-in for dbDelta() in unit tests: records the schema statements.
if ( ! function_exists( 'dbDelta' ) ) {
	function dbDelta( $queries = '' ) {
		$GLOBALS['fc_dbdelta'][] = $queries;
		return array();
	}
}
