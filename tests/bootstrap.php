<?php
// Minimal constants so plugin classes load outside WordPress in unit tests.
define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
require dirname( __DIR__ ) . '/vendor/autoload.php';
