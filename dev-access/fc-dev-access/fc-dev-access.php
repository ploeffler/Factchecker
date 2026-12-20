<?php
/**
 * Plugin Name:       FC Dev Access (nur Testwerkzeug)
 * Description:       Authentifiziert REST-Anfragen über den Header X-FC-Token als festen Testbenutzer. Nur für Test-Installationen, kein Teil von FactChecker.
 * Version:           1.0.0
 * Requires PHP:      8.1
 * License:           GPL-3.0-or-later
 * Text Domain:       fc-dev-access
 *
 * @package FcDevAccess
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/src/class-authenticator.php';

/*
 * Ohne die Konstante FC_DEV_ACCESS_TOKEN_HASH in wp-config.php tut das Plugin nichts:
 * keine Hooks, keine Datenbankzugriffe.
 */
if ( ! defined( 'FC_DEV_ACCESS_TOKEN_HASH' ) || defined( 'FC_DEV_ACCESS_DISABLED' ) && FC_DEV_ACCESS_DISABLED ) {
	return;
}

\FcDevAccess\Authenticator::register();
