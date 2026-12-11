<?php
/**
 * Removes the plugin's capability from every role when the plugin is deleted.
 * Form submissions belong to Breakdance and are never touched.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

function bdfd_remove_caps() {
	foreach ( wp_roles()->role_objects as $role ) {
		$role->remove_cap( 'bdformdisplay_view_submissions' );
	}
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $bdfd_site_id ) {
		switch_to_blog( $bdfd_site_id );
		bdfd_remove_caps();
		restore_current_blog();
	}
} else {
	bdfd_remove_caps();
}
