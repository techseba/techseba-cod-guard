<?php
/**
 * Uninstall handler: removes the plugin settings option.
 * Order notes and order meta created while the plugin was active are
 * kept, as they are part of the store's order history.
 *
 * @package Techseba_COD_Guard
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'techseba_cod_guard_settings' );
