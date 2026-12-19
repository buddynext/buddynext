<?php
/**
 * Loaded with wp --require before bin/qa-catalog-check.php: admin classes register their
 * menus only under is_admin(), so the guard has to run as an admin request.
 *
 * @package BuddyNext
 */

define( 'WP_ADMIN', true );
